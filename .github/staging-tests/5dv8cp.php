<?php

use App\Models\EducationNoteActivity;
use App\Models\EducationReportActivity;
use App\Models\Lead;
use App\Models\User;
use App\Services\Reports\EducationReportService;
use App\Services\Reports\ReportPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$run = getenv('QA_RUN');
if (DB::connection()->getDatabaseName() !== 'epathways_staging' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);
$mode = getenv('QA_MODE');
$prefix = "QA Report {$run}";
$email = "qa-5dv-{$run}@example.test";
try {
    if ($mode === 'cleanup') {
        $ids = Lead::query()->where('first_name', $prefix)->pluck('id');
        EducationReportActivity::withTrashed()->whereIn('lead_id', $ids)->forceDelete();
        EducationNoteActivity::whereIn('lead_id', $ids)->delete();
        Lead::whereIn('id', $ids)->delete();
        foreach (User::whereIn('email', [$email, str_replace('@', '-recorder@', $email)])->get() as $user) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->forceFill(['is_active' => false, 'password' => Str::random(64), 'remember_token' => null])->saveQuietly();
            $user->deleteQuietly();
        }
        echo '{}';
        exit;
    }
    if (! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Services/Reports/EducationReportService.php'))) exit(1);
    $period = ReportPeriod::fromRequest(Request::create('/portal/education/reports', 'GET', ['preset' => 'this_week']));
    $password = Str::random(48);
    $data = DB::transaction(function () use ($email, $prefix, $password, $period) {
        $viewer = User::withoutEvents(fn () => User::create([
            'name' => 'Education QA Viewer', 'role' => 'education', 'email' => $email, 'password' => $password, 'is_active' => true,
        ]));
        $actor = User::withoutEvents(fn () => User::create([
            'name' => 'Education QA Recorder', 'role' => 'education', 'email' => str_replace('@', '-recorder@', $email),
            'password' => Str::random(64), 'is_active' => false,
        ]));
        $today = $period->now->toDateString();
        $stamp = $period->now->subSeconds(5)->utc();
        $leads = [];
        foreach (['Note and manual', 'Manual only', 'Client update only'] as $label) {
            $lead = Lead::withoutEvents(fn () => Lead::create([
                'first_name' => $prefix, 'last_name' => $label, 'is_student' => true, 'education_stage' => 'Pre-Screening Done',
                'stage_history' => [['department' => 'education', 'stage' => 'Pre-Screening Done', 'at' => $stamp->toIso8601String()]],
            ]));
            $leads[] = $lead;
            if ($label !== 'Client update only') {
                EducationReportActivity::withoutEvents(fn () => EducationReportActivity::create([
                    'user_id' => $actor->id, 'lead_id' => $lead->id, 'kind' => 'follow_up',
                    'occurred_on' => $today, 'submission_key' => (string) Str::uuid(),
                ]));
            }
        }
        foreach ([$leads[0], $leads[0], $leads[2]] as $index => $lead) {
            EducationNoteActivity::create(['lead_id' => $lead->id, 'user_id' => $actor->id, 'author_name' => $actor->name,
                'activity' => $index === 2 ? 'update' : 'follow_up', 'posted_at' => $stamp->copy()->subSeconds($index)]);
        }
        auth()->setUser($viewer);
        $report = app(EducationReportService::class)->build($period);
        $rows = collect($report['summary']['follow_up_clients']);
        $fixtures = $rows->filter(fn ($row) => str_starts_with($row['name'], $prefix))->pluck('id')->sort()->values()->all();
        if ($fixtures !== [$leads[0]->id, $leads[1]->id]) throw new RuntimeException('Incorrect distinct follow-up fixtures.');
        return ['count' => $rows->count(), 'screened' => collect($report['departments']['education']['stages'])
            ->firstWhere('stage', 'Pre-Screening Done')['count']];
    });
    echo json_encode($data + compact('email', 'password', 'prefix'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Education fixture failed during '.$mode.' ('.$error::class.' at '.basename($error->getFile()).':'.$error->getLine().').'.PHP_EOL);
    exit(1);
}
