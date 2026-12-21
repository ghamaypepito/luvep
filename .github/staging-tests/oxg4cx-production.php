<?php

use App\Models\Lead;
use App\Services\Reports\EducationReportService;
use App\Services\Reports\EducationStageHistory;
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
    $students = EducationStageHistory::withEnrolmentEvidence(Lead::inStudentsRegister()->where('is_student', true)
        ->select(['id', 'stage_history', 'student_converted_at', 'student_converted_by']))->get();
    $stages = ['Pre-Screening Done', 'Proposal Sent', 'School Enrolment', 'Approved Visa', 'Declined Visa'];
    foreach (['today', 'this_week', 'last_week'] as $preset) {
        $p = ReportPeriod::fromRequest(Request::create('/portal/education/reports', 'GET', compact('preset')));
        $totals = array_fill_keys($stages, ['current' => [], 'accumulated' => []]);
        foreach ($students as $student) {
            foreach (EducationStageHistory::recorded($student, $p->now) as $event) {
                if ($event['department'] !== 'education' || ! isset($totals[$event['stage']])) continue;
                if ($event['at']->lt($p->start)) {
                    $totals[$event['stage']]['accumulated'][$student->id] = true;
                } elseif ($event['at']->lt($p->end)) {
                    $totals[$event['stage']]['current'][$student->id] = true;
                }
            }
        }
        $report = collect(app(EducationReportService::class)->build($p)['departments']['education']['stages'])->keyBy('stage');
        $counts = [];
        foreach ($totals as $stage => $groups) {
            $card = $report->get($stage) ?? ['count' => 0, 'accumulated' => 0, 'clients' => []];
            $ids = array_column($card['clients'], 'id');
            $expected = array_keys($groups['current']);
            sort($ids);
            sort($expected);
            if ($ids !== $expected || $card['count'] !== count($expected)
                || $card['accumulated'] !== count($groups['accumulated'])) {
                throw new RuntimeException('Status history and report differ for the selected period.');
            }
            $counts[$stage] = ['current' => $card['count'], 'accumulated' => $card['accumulated']];
        }
        echo json_encode(['preset' => $preset, 'from_nz' => $p->start->toDateString(), 'to_nz' => $p->end->subDay()->toDateString(),
            'accumulated_through_nz' => $p->start->subDay()->toDateString(), 'counts' => $counts, 'drilldown_matches' => true], JSON_THROW_ON_ERROR).PHP_EOL;
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Production status check failed ('.$error::class.' at '.basename($error->getFile()).':'.$error->getLine().').'.PHP_EOL);
    exit(1);
}
