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
$origin = 'https://luvep.com';
if (realpath(getcwd()) !== '/var/www/epathways-production' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_production') {
    exit(1);
}

$schoolName = "Schools Cohort Live QA {$run}";
$email = "qa-93t4kx-live-{$run}@example.test";
$studentPrefix = "qa-93t4kx-live-{$run}-student-";

try {
    if ($mode === 'cleanup') {
        $user = User::where('email', $email)->where('name', 'Schools QA Staff')->first();
        if ($user) {
            DB::transaction(function () use ($user) {
                $user->forceFill(['is_active' => false, 'password' => Str::random(64), 'remember_token' => null])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            });
        }
        DB::transaction(function () use ($schoolName, $user, $studentPrefix) {
            $school = School::where('name', $schoolName)->first();
            if ($school) {
                $addresses = array_map(fn ($month) => $studentPrefix.$month.'@example.test', ['february', 'july', 'march']);
                $students = Lead::where('school_id', $school->id)->whereIn('email', $addresses)->get();
                $program = Program::where('school_id', $school->id)->where('title', 'QA Business')->where('status', 'draft')->sole();
                SchoolWorkspaceRecord::where('school_id', $school->id)->where('program_id', $program->id)
                    ->where('kind', 'enrolment')->whereIn('lead_id', $students->pluck('id'))->delete();
                $students->each(function (Lead $lead) {
                    $lead->studyPlans()->delete();
                    $lead->forceDeleteQuietly();
                });
                $program->deleteQuietly();
                $school->deleteQuietly();
            }
            $user?->forceDeleteQuietly();
        });
        fwrite(STDOUT, "Disposable Schools records and account removed.\n");
        exit;
    }
    $deployed = json_decode(file_get_contents('.deployment-source.json'), true, flags: JSON_THROW_ON_ERROR);
    if ($mode !== 'setup' || ($deployed['commit'] ?? null) !== 'd331049a8aebb685541c9e5edf98186845ca6ba7'
        || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'resources/js/pages/portal/education/SchoolWorkspace.jsx'))) {
        throw new RuntimeException('Production does not match the approved deployment.');
    }
    $fixture = DB::transaction(function () use ($origin, $schoolName, $email, $studentPrefix) {
        if (School::where('name', $schoolName)->exists() || User::withTrashed()->where('email', $email)->exists()) {
            throw new RuntimeException('Disposable production data already exists.');
        }
        $password = Str::random(64);
        User::withoutEvents(fn () => User::create(['name' => 'Schools QA Staff', 'email' => $email, 'password' => $password,
            'role' => 'education', 'is_active' => true]));
        $school = School::create(['name' => $schoolName, 'country' => 'New Zealand']);
        $program = Program::create(['title' => 'QA Business', 'school_id' => $school->id, 'level' => 7, 'category' => 'bachelors',
            'status' => 'draft', 'intake_months' => 'February, July', 'tuition_fee' => 12000]);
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
    fwrite(STDERR, 'Schools fixture error ('.$error::class.'): '.($error::class === RuntimeException::class ? $error->getMessage() : 'Operation failed.').PHP_EOL);
    exit(1);
}
