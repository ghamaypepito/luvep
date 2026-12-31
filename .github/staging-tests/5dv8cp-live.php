<?php

use App\Models\{ActivityLog, EducationNoteActivity, EducationReportActivity, Lead, User};
use App\Services\Reports\{ReportPeriod, ReportWeek};
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
if (realpath(getcwd()) !== '/var/www/epathways-production' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== 'https://luvep.com' || DB::connection()->getDatabaseName() !== 'epathways_production') exit(1);

$prefix = "QA Follow-up {$run}";
$email = "qa-5dv8cp-{$run}@example.test";
$labels = ['Both sources', 'Manual only', 'Note only', 'Update only', 'Last week only'];
$leadEmails = array_map(fn ($n) => "qa-5dv8cp-{$run}-lead-{$n}@example.test", array_keys($labels));

if ($mode === 'cleanup') {
    DB::transaction(function () use ($email, $prefix, $leadEmails) {
        $leads = Lead::withTrashed()->where('first_name', $prefix)->whereIn('email', $leadEmails)->get();
        foreach ($leads as $lead) {
            EducationReportActivity::withTrashed()->where('lead_id', $lead->id)->forceDelete();
            EducationNoteActivity::where('lead_id', $lead->id)->delete();
            $lead->forceDeleteQuietly();
        }
        foreach (User::withTrashed()->where('email', $email)->get() as $user) {
            ActivityLog::where('user_id', $user->id)->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->forceDeleteQuietly();
        }
    });
    if (Lead::withTrashed()->whereIn('email', $leadEmails)->exists() || User::withTrashed()->where('email', $email)->exists()) exit(1);
    echo "Verified removal of the exact test leads, activity records and test account.\n";
    exit;
}

if ($mode !== 'setup'
    || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Services/Reports/EducationReportService.php'))) exit(1);

$password = Str::random(64);
$now = CarbonImmutable::now(ReportPeriod::TIMEZONE);
$thisWeek = ReportWeek::forPreset('this_week', $now);
$stamp = $now->subSeconds(5)->max($thisWeek->start)->utc();
$lastWeek = ReportWeek::forPreset('last_week', $now);
DB::transaction(function () use ($email, $password, $prefix, $labels, $leadEmails, $now, $stamp, $lastWeek) {
    $viewer = User::withoutEvents(fn () => User::create([
        'name' => 'QA Follow-up Report', 'role' => 'education', 'email' => $email,
        'password' => $password, 'is_active' => true,
    ]));
    foreach ($labels as $n => $label) {
        $lead = Lead::withoutEvents(fn () => Lead::create([
            'first_name' => $prefix, 'last_name' => $label, 'email' => $leadEmails[$n],
            'is_student' => true, 'education_stage' => 'Pre-Screening Done',
        ]));
        if (in_array($n, [0, 1, 4], true)) {
            EducationReportActivity::withoutEvents(fn () => EducationReportActivity::create([
                'user_id' => $viewer->id, 'lead_id' => $lead->id, 'kind' => 'follow_up',
                'occurred_on' => ($n === 4 ? $lastWeek->start : $now)->toDateString(),
                'submission_key' => (string) Str::uuid(),
            ]));
        }
        if (in_array($n, [0, 2, 3], true)) {
            $count = $n === 0 ? 2 : 1;
            for ($i = 0; $i < $count; $i++) {
                EducationNoteActivity::create([
                    'lead_id' => $lead->id, 'user_id' => $viewer->id, 'author_name' => $viewer->name,
                    'activity' => $n === 3 ? 'update' : 'follow_up', 'posted_at' => $stamp,
                ]);
            }
        }
    }
});

echo json_encode(compact('email', 'password', 'prefix', 'labels'), JSON_THROW_ON_ERROR);
