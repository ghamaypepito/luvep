<?php

use App\Models\Lead;
use App\Models\Program;
use App\Models\School;
use App\Models\SchoolWorkspaceRecord;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
$origin = 'https://staging.epathways.co.nz';
if (realpath(getcwd()) !== '/var/www/epathways-staging' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging') {
    exit(1);
}

$schoolName = "Schools Cohort QA {$run}";
$email = "qa-93t4kx-{$run}@example.test";
$studentPrefix = "qa-93t4kx-{$run}-student-";

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($schoolName, $email, $studentPrefix) {
            $school = School::where('name', $schoolName)->first();
            if ($school) {
                SchoolWorkspaceRecord::where('school_id', $school->id)->delete();
                Lead::where('school_id', $school->id)->where('email', 'like', $studentPrefix.'%@example.test')->get()->each(function (Lead $lead) {
                    $lead->studyPlans()->delete();
                    $lead->forceDeleteQuietly();
                });
                Program::where('school_id', $school->id)->where('title', 'QA Business')->delete();
                $school->deleteQuietly();
            }
            if ($user = User::where('email', $email)->first()) {
                $user->forceFill(['is_active' => false, 'password' => Str::random(64), 'remember_token' => null])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
                $user->forceDeleteQuietly();
            }
        });
        exit;
    }
    if ($mode !== 'setup' || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'resources/js/pages/portal/education/SchoolWorkspace.jsx'))) {
        throw new RuntimeException('Staging does not match the reviewed Schools component.');
    }
    $fixture = DB::transaction(function () use ($origin, $schoolName, $email, $studentPrefix) {
        if (School::where('name', $schoolName)->exists() || User::withTrashed()->where('email', $email)->exists()) {
            throw new RuntimeException('Synthetic staging data already exists.');
        }
        $password = Str::random(64);
        User::withoutEvents(fn () => User::create(['name' => 'Schools QA Staff', 'email' => $email, 'password' => $password,
            'role' => 'education', 'is_active' => true]));
        $school = School::create(['name' => $schoolName, 'country' => 'New Zealand', 'contacts' => [
            ['name' => 'School QA Contact', 'email' => 'school-collaboration@example.test'],
        ]]);
        $program = Program::create(['title' => 'QA Business', 'school_id' => $school->id, 'level' => 7, 'category' => 'bachelors',
            'status' => 'published', 'intake_months' => 'February, July', 'tuition_fee' => 12000]);
        $students = [];
        foreach (['February' => 'Started Course', 'July' => 'School Enrolment', 'March' => 'Course Ongoing'] as $month => $stage) {
            $students[$month] = Lead::withoutEvents(fn () => Lead::create(['first_name' => $month, 'last_name' => 'QA Student',
                'email' => $studentPrefix.strtolower($month).'@example.test', 'lead_id' => Lead::generateLeadId(),
                'tracking_code' => Lead::generateTrackingCode(), 'school_id' => $school->id, 'is_student' => true, 'education_stage' => $stage]));
        }
        foreach (['February' => ['Currently Studying', '2027-02-15'], 'July' => ['Enrolled', null]] as $month => [$status, $startsOn]) {
            SchoolWorkspaceRecord::create(['kind' => 'enrolment', 'school_id' => $school->id, 'program_id' => $program->id,
                'lead_id' => $students[$month]->id, 'data' => ['status' => $status, 'starts_on' => $startsOn, 'intake' => $month.' 2027']]);
        }
        $students['March']->studyPlans()->create(['preferred_course' => $program->title, 'qualification_level' => '',
            'program_schools' => [$school->name], 'program_intakes' => [['program' => $program->title, 'intake' => 'March 2027']]]);
        return [...compact('origin', 'schoolName', 'email', 'password'), 'schoolId' => $school->id];
    });
    echo json_encode($fixture, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Schools fixture error ('.$error::class.'): '.$error->getMessage().PHP_EOL);
    exit(1);
}
