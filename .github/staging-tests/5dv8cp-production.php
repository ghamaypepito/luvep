<?php

use App\Models\EducationNoteActivity;
use App\Models\EducationReportActivity;
use App\Models\User;
use App\Services\Reports\EducationNoteActivityReport;
use App\Services\Reports\EducationReportService;
use App\Services\Reports\ReportPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

if (realpath(getcwd()) !== '/var/www/epathways-production') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$marker = is_file('.deployment-source.json') ? json_decode(file_get_contents('.deployment-source.json'), true) : null;
if (! $app->environment('production') || rtrim(config('app.url'), '/') !== 'https://luvep.com'
    || DB::connection()->getDatabaseName() === 'epathways_staging'
    || ($marker['repository'] ?? null) !== 'ghamaypepito/luvep'
    || ($marker['commit'] ?? null) !== getenv('QA_RELEASE')) exit(1);

try {
    $emma = User::where('role', 'education')->where('is_active', true)
        ->whereRaw('LOWER(TRIM(name)) = ?', ['emma ceballo'])->sole();

    foreach (['this_week', 'last_week'] as $preset) {
        $period = ReportPeriod::fromRequest(Request::create('/portal/education/reports', 'GET', compact('preset')));
        $clientIds = EducationNoteActivityReport::clients()->select('id');
        $notes = EducationNoteActivity::whereIn('lead_id', $clientIds)
            ->whereBetween('posted_at', [$period->start->utc(), $period->now->utc()])
            ->where('posted_at', '<', $period->end->utc());
        $activities = EducationReportActivity::whereIn('lead_id', $clientIds)
            ->whereBetween('occurred_on', [$period->start->toDateString(), $period->end->subDay()->toDateString()])
            ->where('occurred_on', '<=', $period->now->toDateString());
        $matches = (clone $notes)->where('activity', 'follow_up')->distinct()->pluck('lead_id')
            ->merge((clone $activities)->where('kind', 'follow_up')->distinct()->pluck('lead_id'))
            ->unique()->map(fn ($id) => (int) $id)->sort()->values();
        $emmaClients = (clone $notes)->where('activity', 'follow_up')->where('user_id', $emma->id)->distinct()->pluck('lead_id')
            ->merge((clone $activities)->where('kind', 'follow_up')->where('user_id', $emma->id)->distinct()->pluck('lead_id'))
            ->unique()->map(fn ($id) => (int) $id)->sort()->values();
        $report = app(EducationReportService::class)->build($period);
        $reportIds = collect($report['summary']['follow_up_clients'])->pluck('id')->map(fn ($id) => (int) $id)->sort()->values();
        if ($matches->all() !== $reportIds->all() || $emmaClients->diff($reportIds)->isNotEmpty()) {
            throw new RuntimeException('The report did not reconcile with the recorded follow-up sources.');
        }
        echo json_encode([
            'period' => $preset,
            'from_nz' => $period->start->toDateString(),
            'to_nz' => $period->end->subDay()->toDateString(),
            'department_clients' => $reportIds->count(),
            'emma_clients_in_list' => $emmaClients->count(),
            'emma_other_note_events' => (clone $notes)->where('activity', 'update')->where('user_id', $emma->id)->count(),
            'exact_client_set_match' => true,
        ], JSON_THROW_ON_ERROR).PHP_EOL;
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Education live reconciliation failed ('.$error::class.' at '.basename($error->getFile()).':'.$error->getLine().').'.PHP_EOL);
    exit(1);
}
