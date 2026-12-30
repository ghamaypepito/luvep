<?php

use App\Models\{ActivityLog, EnglishClass, EnglishInstructor, Lead, User};
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
$origin = 'https://staging.epathways.co.nz';
if (realpath(getcwd()) !== '/var/www/epathways-staging' || !preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging') exit(1);

$tag = substr(hash('sha256', $run), 0, 7);
$roles = ['english', 'admin', 'sales'];
$emails = array_combine($roles, array_map(fn ($role) => "qa-pte-{$role}-{$run}@example.test", $roles));
$instructorEmail = "qa-instructor-{$run}@example.test";
$otherEmail = "qa-other-instructor-{$run}@example.test";
$learnerEmail = "qa-learner-{$run}@example.test";
$instructorName = "QA PTE Instructor {$tag}";
$learnerName = "QA PTE Learner {$tag}";
$legacyName = "QA Existing Class {$tag}";
$className = "QA PTE Review Class {$tag}";
$otherClassName = "QA Other Class {$tag}";
$legacyInstructor = "QA Admin {$tag}";

if ($mode === 'cleanup') {
    DB::transaction(function () use ($emails, $className, $legacyName, $otherClassName, $learnerEmail, $instructorEmail, $otherEmail) {
        $ids = User::withTrashed()->whereIn('email', $emails)->pluck('id');
        EnglishClass::withTrashed()->whereIn('name', [$className, $legacyName, $otherClassName])
            ->get()->each(fn ($class) => $class->forceDeleteQuietly());
        EnglishInstructor::whereIn('email', [$instructorEmail, $otherEmail])->delete();
        Lead::withTrashed()->where('email', $learnerEmail)->get()->each(fn ($lead) => $lead->forceDeleteQuietly());
        ActivityLog::whereIn('user_id', $ids)->delete();
        DB::table('sessions')->whereIn('user_id', $ids)->delete();
        User::withTrashed()->whereIn('id', $ids)->get()->each(fn ($user) => $user->forceDeleteQuietly());
    });
    echo "Removed synthetic English staging records.\n";
    exit;
}

if (!hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Http/Controllers/Portal/EnglishInstructorController.php'))) {
    throw new RuntimeException('The expected staging revision is absent.');
}

if ($mode === 'verify') {
    $instructor = EnglishInstructor::where('email', $instructorEmail)->sole();
    $learner = Lead::where('email', $learnerEmail)->sole();
    $class = EnglishClass::where('name', $className)->sole();
    $legacy = EnglishClass::where('name', $legacyName)->sole();
    $history = collect($learner->stage_history)->where('department', 'english')->pluck('stage')->all();
    if ($instructor->name !== $instructorName || $class->english_instructor_id !== $instructor->id
        || !$class->enrollments()->where('lead_id', $learner->id)->exists()
        || $legacy->instructor?->email !== $emails['admin'] || $legacy->english_instructor_id !== null
        || $learner->english_stage !== 'For PTE Exam' || $history !== ['PTE Review', 'For PTE Mocktest', 'For PTE Exam']) {
        throw new RuntimeException('Unexpected instructor, enrollment, legacy assignment or learner stage.');
    }
    echo "Verified instructor assignment, enrollment, preserved legacy assignment and three recorded stage changes.\n";
    exit;
}

if ($mode !== 'setup') exit(1);
$password = Str::random(64);
DB::transaction(function () use ($tag, $roles, $emails, $password, $learnerEmail, $learnerName, $otherEmail, $legacyName, $legacyInstructor, $otherClassName) {
    foreach ($roles as $role) {
        $staff[$role] = User::withoutEvents(fn () => User::create([
            'name' => $role === 'admin' ? $legacyInstructor : "QA ".ucfirst($role)." {$tag}",
            'email' => $emails[$role], 'role' => $role, 'is_active' => true, 'password' => $password,
        ]));
    }
    Lead::withoutEvents(fn () => Lead::create([
        'lead_id' => Lead::generateLeadId(), 'first_name' => $learnerName, 'last_name' => '',
        'email' => $learnerEmail, 'is_english_student' => true, 'english_stage' => 'DIY Review',
    ]));
    $other = EnglishInstructor::withoutEvents(fn () => EnglishInstructor::create(['name' => "QA Other Instructor {$tag}", 'email' => $otherEmail]));
    EnglishClass::withoutEvents(fn () => EnglishClass::create([
        'name' => $legacyName, 'instructor_id' => $staff['admin']->id, 'status' => 'scheduled',
    ]));
    EnglishClass::withoutEvents(fn () => EnglishClass::create([
        'name' => $otherClassName, 'english_instructor_id' => $other->id, 'status' => 'scheduled',
    ]));
});
echo json_encode(compact('origin', 'emails', 'password', 'learnerName', 'instructorName', 'instructorEmail', 'legacyName', 'legacyInstructor', 'className', 'otherClassName'), JSON_THROW_ON_ERROR);
