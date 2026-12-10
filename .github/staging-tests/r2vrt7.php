<?php

use App\Models\Lead;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

$email = "qa-r2vrt7-staff-{$run}@example.test";
$studentEmail = "qa-r2vrt7-student-{$run}@example.test";
$firstName = 'Taylor';
$lastName = 'English QA '.$run;
$name = $firstName.' '.$lastName;
$staff = fn () => User::where('email', $email)->where('role', 'education');
$student = fn () => Lead::where('email', $studentEmail)->where('first_name', $firstName)->where('last_name', $lastName);

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($staff, $student) {
            if ($lead = $student()->first()) {
                Lead::withoutEvents(fn () => $lead->delete());
            }
            if ($user = $staff()->first()) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
        });
        echo "Synthetic student archived and temporary access disabled.\n";
        exit;
    }

    if (! hash_equals(getenv('PROFILE_QA_HASH') ?: '', hash_file('sha256', 'app/Http/Controllers/Portal/EducationController.php'))
        || ! Schema::hasColumns('leads', ['english_sessions', 'english_tutor', 'english_payment'])
        || ! DB::table('migrations')->where('migration', '2026_12_08_100000_add_english_details_to_leads')->exists()) {
        throw new RuntimeException('The expected staging build and migration are required');
    }

    if ($mode === 'verify') {
        $lead = $student()->sole();
        if ((int) $lead->english_sessions !== 6 || $lead->english_tutor !== 'Frances'
            || $lead->english_payment !== 'Review + exam' || $lead->english_assignee !== 'Paula'
            || $lead->student_payment !== 'QA existing payment' || $lead->english_stage !== 'PTE Review'
            || $lead->education_stage !== 'School Enrolment' || $lead->immigration_stage !== null) {
            throw new RuntimeException('Saved English values or other student fields did not match');
        }
        echo "Staging database verified sessions, tutor and English payment plus the existing assignee, general payment and stages.\n";
        exit;
    }

    if ($mode !== 'setup' || User::withTrashed()->where('email', $email)->exists() || Lead::withTrashed()->where('email', $studentEmail)->exists()) {
        throw new RuntimeException('Unexpected fixture setup');
    }

    $password = Str::random(56);
    $leadId = DB::transaction(function () use ($email, $password, $studentEmail, $firstName, $lastName) {
        User::withoutEvents(fn () => User::create([
            'name' => 'Education Staging QA', 'email' => $email, 'password' => $password,
            'role' => 'education', 'is_active' => true,
        ]));
        $lead = Lead::withoutEvents(fn () => Lead::create([
            'first_name' => $firstName, 'last_name' => $lastName, 'email' => $studentEmail,
            'is_student' => true, 'student_converted_at' => now(), 'date_of_engagement' => now(),
            'english_stage' => 'PTE Review', 'english_assignee' => 'Paula',
            'education_stage' => 'School Enrolment', 'student_payment' => 'QA existing payment',
        ]));

        return $lead->id;
    });
    echo json_encode(compact('origin', 'email', 'password', 'leadId', 'name'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, "Staging English details check failed ($mode): ".$error::class."\n");
    exit(1);
}
