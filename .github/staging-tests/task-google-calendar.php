<?php

use App\Models\{ActivityLog, PersonalCalendarGoogleConnection, PersonalCalendarTask, User};
use App\Services\PersonalTaskGoogleCalendar;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
$origin = 'https://staging.epathways.co.nz';
if (realpath(getcwd()) !== '/var/www/epathways-staging' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging') exit(1);

$email = "qa-task-google-{$run}@example.test";
$title = 'QA Google Calendar reminder '.substr(hash('sha256', $run), 0, 7);
$dueOn = now(PersonalCalendarTask::TIMEZONE)->addDay()->toDateString();
if ($mode === 'cleanup') {
    DB::transaction(function () use ($email) {
        $user = User::withTrashed()->where('email', $email)->first();
        if ($user) {
            PersonalCalendarTask::where('user_id', $user->id)->delete();
            ActivityLog::where('user_id', $user->id)->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->forceDeleteQuietly();
        }
    });
    echo "Removed the staging test task and test account.\n";
    exit;
}

if (! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Http/Controllers/Admin/PersonalCalendarGoogleController.php'))) {
    throw new RuntimeException('The expected staging revision is absent.');
}

if ($mode === 'verify') {
    $user = User::where('email', $email)->sole();
    $task = PersonalCalendarTask::where('user_id', $user->id)->sole();
    if ($task->title !== $title || $task->due_on !== $dueOn || PersonalCalendarGoogleConnection::whereKey($user->id)->exists()) {
        throw new RuntimeException('Unexpected staging task or Google connection state.');
    }
    echo "Verified the test task persisted for the staging account.\n";
    exit;
}

if ($mode !== 'setup') exit(1);
$password = Str::random(64);
User::withoutEvents(fn () => User::create([
    'name' => 'QA Task Calendar', 'email' => $email, 'role' => User::ROLE_ADMIN, 'is_active' => true, 'password' => $password,
]));
$googleConfigured = app(PersonalTaskGoogleCalendar::class)->configured();
echo json_encode(compact('origin', 'email', 'password', 'title', 'dueOn', 'googleConfigured'), JSON_THROW_ON_ERROR);
