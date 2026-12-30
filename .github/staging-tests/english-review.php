<?php

use App\Models\{ActivityLog, Lead, User};
use App\Services\ClientPathways;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\{Auth, DB, Notification};
use Illuminate\Support\Str;

$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
$origin = 'https://luvep.com';
if (realpath(getcwd()) !== '/var/www/epathways-production' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_production') exit(1);

$staffEmail = "qa-english-staff-{$run}@example.test";
$adminEmail = "qa-english-admin-{$run}@example.test";
$existingEmail = "qa-english-existing-{$run}@example.test";
$pendingEmail = "qa-english-pending-{$run}@example.test";
$newEmail = "qa-english-new-{$run}@example.test";
$learnerEmails = [$existingEmail, $pendingEmail, $newEmail];
$staffEmails = [$staffEmail, $adminEmail];

if ($mode === 'cleanup') {
    DB::transaction(function () use ($learnerEmails, $staffEmails) {
        foreach (Lead::withTrashed()->whereIn('email', $learnerEmails)->get() as $learner) {
            $learner->studyPlans()->delete();
            ActivityLog::where('properties->subject_type', 'Lead')->where('properties->subject_id', $learner->id)->delete();
            $learner->forceDeleteQuietly();
        }
        foreach (User::withTrashed()->whereIn('email', $staffEmails)->get() as $staff) {
            ActivityLog::where('user_id', $staff->id)->delete();
            DB::table('sessions')->where('user_id', $staff->id)->delete();
            $staff->forceDeleteQuietly();
        }
    });
    echo "Removed exact synthetic learner and staff records.\n";
    exit;
}
if (!hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Http/Controllers/Portal/EnglishController.php'))) {
    throw new RuntimeException('Wrong staging revision.');
}

Notification::fake();
$pathways = app(ClientPathways::class);
if ($mode === 'verify') {
    $existing = Lead::where('email', $existingEmail)->sole();
    $pending = Lead::where('email', $pendingEmail)->sole();
    $new = Lead::where('email', $newEmail)->sole();
    $staff = User::where('email', $staffEmail)->sole();
    Auth::setUser($staff);
    $review = $existing->englishReviewCompletion()->sole();
    if (!$existing->is_student || !$existing->is_english_student || (int) $review->recorded_by !== $staff->id
        || $existing->studyPlans()->sole()->english_test_taken || $pending->englishReviewCompletion()->exists()
        || !$new->is_english_student || $new->is_student) {
        throw new RuntimeException('Wrong review, test result, or learner pathway state.');
    }
    $pathways->add($staff, $new, ['pathway' => 'education']);
    if (!Lead::whereKey($new->id)->where('is_student', true)->where('is_english_student', true)->exists()) {
        throw new RuntimeException('Adding another pathway did not preserve the original learner.');
    }
    echo "Verified original profile reuse, recorded-by staff, pending review, exam data, and adding another pathway to the new learner.\n";
    exit;
}
if ($mode !== 'setup') exit(1);

$password = Str::random(64);
$existingId = DB::transaction(function () use ($staffEmail, $adminEmail, $existingEmail, $pendingEmail, $password, $pathways) {
    User::withoutEvents(fn () => User::create([
        'name' => 'English QA Staff', 'email' => $staffEmail, 'role' => 'english', 'is_active' => true, 'password' => $password,
    ]));
    $admin = User::withoutEvents(fn () => User::create([
        'name' => 'English QA Admin', 'email' => $adminEmail, 'role' => User::ROLE_ADMIN, 'is_active' => true, 'password' => $password,
    ]));
    Auth::setUser($admin);
    $existing = Lead::withoutEvents(fn () => Lead::create([
        'lead_id' => Lead::generateLeadId(), 'first_name' => 'Existing QA', 'last_name' => 'Review Learner',
        'email' => $existingEmail, 'is_student' => true, 'education_stage' => 'New Lead',
    ]));
    $existing->studyPlans()->create([
        'preferred_course' => 'Business', 'qualification_level' => 'Diploma',
        'english_test_taken' => false, 'english_test_type' => 'PTE',
    ]);
    $pathways->add($admin, $existing, ['pathway' => 'english']);
    Lead::withoutEvents(fn () => Lead::create([
        'lead_id' => Lead::generateLeadId(), 'first_name' => 'Pending QA', 'last_name' => 'Review Learner',
        'email' => $pendingEmail, 'is_english_student' => true, 'english_stage' => 'PTE Review',
    ]));
    return $existing->id;
});
echo json_encode(compact('origin', 'staffEmail', 'password', 'existingEmail', 'existingId', 'pendingEmail', 'newEmail'), JSON_THROW_ON_ERROR);
