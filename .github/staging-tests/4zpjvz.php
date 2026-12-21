<?php

use App\Models\Lead;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

$isolated = getenv('QA_ISOLATED') === '1';
if (! $isolated && realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$origin = $isolated ? 'http://127.0.0.1:8020' : 'https://staging.epathways.co.nz';
$allowedDatabase = $isolated
    ? $app->environment('testing') && DB::connection()->getDriverName() === 'sqlite'
        && DB::connection()->getDatabaseName() === getcwd().'/database/qa-4zpjvz.sqlite'
    : DB::connection()->getDatabaseName() === 'epathways_staging';
$run = getenv('QA_RUN');
if (rtrim(config('app.url'), '/') !== $origin || ! $allowedDatabase
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);

$adminEmail = "qa-4zpjvz-{$run}@example.test";
$labels = ['Corrected intake', 'Confirmed enrolment', 'Progressed to enrolment'];
$emails = array_map(fn ($index) => "qa-4zpjvz-{$index}-{$run}@example.test", array_keys($labels));
Mail::fake();
try {
    if (getenv('QA_MODE') === 'cleanup') {
        Lead::whereIn('email', $emails)->get()->each->forceDelete();
        foreach (User::withTrashed()->where('email', $adminEmail)->get() as $user) {
            $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(64)])->saveQuietly();
            if (! $isolated) DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        echo '{}';
        exit;
    }
    if (getenv('QA_MODE') !== 'setup' || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Services/Reports/EducationStageHistory.php'))) {
        throw new RuntimeException('Wrong staging revision.');
    }
    $password = Str::random(48);
    $date = '2024-05-14';
    $result = DB::transaction(function () use ($origin, $run, $adminEmail, $password, $date, $labels, $emails) {
        $staff = User::withoutEvents(fn () => User::create([
            'name' => 'Education Reports QA', 'email' => $adminEmail, 'password' => $password,
            'role' => 'admin', 'is_active' => true,
        ]));
        $intake = $date.'T00:30:00Z';
        $event = fn ($stage, $at) => ['department' => 'education', 'stage' => $stage, 'at' => $date.'T'.$at.'Z', 'by_id' => $staff->id];
        $seed = $event('School Enrolment', '00:30:00');
        $screened = $event('Pre-Screening Done', '00:36:00');
        $histories = [
            [$seed, $screened],
            [$seed + ['selected_at_intake' => true], $screened],
            [$event('Pre-Screening Done', '00:30:00'), $event('School Enrolment', '00:45:00')],
        ];
        $names = [];
        foreach ($labels as $index => $label) {
            $last = 'QA '.substr($run, -6);
            Lead::withoutEvents(fn () => Lead::create([
                'lead_id' => Lead::generateLeadId(), 'tracking_code' => Lead::generateTrackingCode(),
                'first_name' => $label, 'last_name' => $last, 'email' => $emails[$index],
                'is_student' => true, 'student_converted_at' => $intake, 'student_converted_by' => $staff->id,
                'education_stage' => $index === 2 ? 'School Enrolment' : 'Pre-Screening Done',
                'stage_history' => $histories[$index],
            ]));
            $names[] = $label.' '.$last;
        }

        return compact('origin', 'adminEmail', 'password', 'date', 'names');
    });
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Education report staging fixture failed ('.$error::class.').'.PHP_EOL);
    exit(1);
}
