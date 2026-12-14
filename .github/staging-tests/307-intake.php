<?php

use App\Models\Lead;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || !preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);

$email = 'qa-307-intake-education-'.$run.'@example.test';
$studentPrefix = 'qa-307-intake-student-'.$run.'-';
$schools = ["Intake QA {$run} Alpha", "Intake QA {$run} Harbour", "Intake QA {$run} Offers"];

try {
    if ($mode === 'cleanup') {
        if ($user = User::where('email', $email)->where('role', 'education')->first()) {
            $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        Lead::withoutEvents(fn () => Lead::where('email', 'like', $studentPrefix.'%@example.test')->get()->each->forceDelete());
        echo "Synthetic intake students removed and Education test login disabled.\n";
        exit(0);
    }
    if ($mode !== 'setup' || !hash_equals((string) getenv('INTAKE_HASH'), hash_file('sha256', 'resources/js/components/education/IntakeReport.jsx'))) {
        fwrite(STDERR, "The expected Intake Report commit is not on staging.\n");
        exit(1);
    }

    $password = Str::random(48);
    DB::transaction(function () use ($email, $password, $schools, $studentPrefix) {
        User::withoutEvents(fn () => User::create([
            'name' => 'Education Intake QA', 'email' => $email, 'password' => $password,
            'role' => 'education', 'is_active' => true,
        ]));
        $records = [
            ['Started Course', '2025-01-10', $schools[0], []],
            ['Unconditional Offer', '2025-10-01', $schools[0], [['department' => 'education', 'stage' => 'School Enrolment', 'at' => '2025-09-01T00:00:00Z']]],
            ['Started Course', '2025-05-01', null, []],
            ['Started Course', 'February 2026', $schools[0], []],
            ['Started Course', '2026-02-03', $schools[1], []],
            ['School Enrollment', '2026-06-01', $schools[1], []],
            ['Conditional Offer', '2026-06-01', $schools[2], []],
            ['Started Course', 'November', $schools[0], []],
            ['Started Course', '2027-01-01', $schools[0], []],
        ];
        foreach ($records as $i => [$stage, $intake, $school, $history]) {
            $student = Lead::withoutEvents(fn () => Lead::create([
                'first_name' => 'Synthetic', 'last_name' => 'Intake report QA',
                'email' => $studentPrefix.$i.'@example.test', 'is_student' => true,
                'education_stage' => $stage, 'student_school' => $school, 'stage_history' => $history,
            ]));
            $student->studyPlans()->create(['qualification_level' => '', 'preferred_intake' => $intake]);
            if ($i === 0) {
                $student->studyPlans()->create(['qualification_level' => '', 'preferred_intake' => '2026-08-01']);
            }
        }
    });

    echo json_encode(compact('origin', 'email', 'password', 'schools'), JSON_THROW_ON_ERROR);
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging intake fixture failed ('.$error::class.').'.PHP_EOL);
    exit(1);
}
