<?php

use App\Models\{Lead, User};
use App\Notifications\LeadConvertedToDepartment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('PROFILE_QA_RUN');
$mode = getenv('PROFILE_QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}

$email = "qa-5f9xbp-staff-{$run}@example.test";
$studentEmail = "qa-5f9xbp-student-{$run}@example.test";
$staff = fn () => User::where('email', $email)->where('role', 'education');
$student = fn () => Lead::where('email', $studentEmail)->where('first_name', 'Taylor')->where('last_name', 'Pathway Test');

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($staff, $student) {
            if ($lead = $student()->first()) {
                DB::table('notifications')->where('type', LeadConvertedToDepartment::class)
                    ->where('data->lead_id', $lead->id)->delete();
                Lead::withoutEvents(fn () => $lead->delete());
            }
            if ($user = $staff()->first()) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
        });
        echo "Synthetic student archived, test notifications cleared, and temporary access disabled.\n";
        exit;
    }

    if (! hash_equals(getenv('PROFILE_QA_HASH') ?: '', hash_file('sha256', 'app/Models/Lead.php'))
        || ! in_array('Emma', Lead::ENGLISH_STAGE_ASSIGNEES, true)) {
        throw new RuntimeException('Expected staging build is required');
    }

    if ($mode === 'verify') {
        $lead = $student()->sole();
        if (! $lead->is_english_student || $lead->english_stage !== 'PTE Review' || $lead->english_assignee !== 'Emma'
            || ! $lead->is_student || $lead->education_stage !== 'School Enrolment') {
            throw new RuntimeException('Expected durable English and Education pathway values');
        }
        echo "Staging database confirmed Emma as the English assignee and PTE Review as the starting stage.\n";
        exit;
    }

    if ($mode !== 'setup' || User::withTrashed()->where('email', $email)->exists() || Lead::withTrashed()->where('email', $studentEmail)->exists()) {
        throw new RuntimeException('Unexpected staging fixture');
    }

    $password = Str::random(56);
    $leadId = DB::transaction(function () use ($email, $password, $studentEmail) {
        User::withoutEvents(fn () => User::create([
            'name' => 'Education Staging QA', 'email' => $email, 'password' => $password,
            'role' => 'education', 'is_active' => true,
        ]));
        $lead = Lead::withoutEvents(fn () => Lead::create([
            'first_name' => 'Taylor', 'last_name' => 'Pathway Test', 'email' => $studentEmail,
            'is_student' => true, 'student_converted_at' => now(), 'education_stage' => 'School Enrolment',
        ]));

        return $lead->id;
    });
    echo json_encode(compact('origin', 'email', 'password', 'leadId'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, "Staging pathway verification failed ($mode): ".$error::class."\n");
    exit(1);
}