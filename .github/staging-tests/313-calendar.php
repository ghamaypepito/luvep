<?php

use App\Models\PersonalCalendarTask;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}

$email = "qa-313-calendar-{$run}@example.test";
$accounts = fn () => User::where('email', $email)->where('role', User::ROLE_ADMIN);

try {
    if ($mode === 'cleanup') {
        if ($user = $accounts()->first()) {
            DB::transaction(function () use ($user) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
                PersonalCalendarTask::where('user_id', $user->id)->delete();
                $user->notifications()->where('type', 'like', 'personal_calendar.%')->delete();
            });
        }
        echo "Synthetic Admin disabled and its calendar data removed.\n";
        exit(0);
    }

    if (! hash_equals((string) getenv('QA_SOURCE_HASH'), hash_file('sha256', 'resources/js/pages/admin/PersonalCalendar.jsx'))) {
        throw new RuntimeException('Expected calendar source is not deployed.');
    }
    $day = now(PersonalCalendarTask::TIMEZONE)->toImmutable();
    $today = $day->toDateString();
    $yesterday = $day->subDay()->toDateString();
    $tomorrow = $day->addDay()->toDateString();

    if ($mode === 'setup') {
        $password = Str::random(56);
        User::withoutEvents(fn () => User::create([
            'name' => 'Calendar QA Admin', 'email' => $email, 'password' => $password,
            'role' => User::ROLE_ADMIN, 'is_active' => true,
        ]));
        echo json_encode(compact('origin', 'email', 'password', 'today', 'yesterday', 'tomorrow'), JSON_THROW_ON_ERROR);
        exit(0);
    }
    if ($mode !== 'remind') {
        exit(1);
    }

    $user = $accounts()->where('is_active', true)->sole();
    $tasks = PersonalCalendarTask::where('user_id', $user->id)->get()->keyBy('title');
    if ($tasks->count() !== 4
        || $tasks->get('Reconcile yesterday’s report')?->due_on !== $yesterday
        || $tasks->get('Review today’s priorities')?->due_on !== $today
        || $tasks->get('Prepare tomorrow’s agenda')?->due_on !== $tomorrow
        || ! $tasks->get('Completed check-in')?->completed_at) {
        throw new RuntimeException('Unexpected Admin calendar fixture state.');
    }

    if (Artisan::call('schedule:list') !== 0 || ! str_contains(Artisan::output(), 'personal-calendar:remind')) {
        throw new RuntimeException('The reminder command is not registered in the scheduler.');
    }
    // Limit the real deployed reminder command to the synthetic account, in this PHP process only.
    PersonalCalendarTask::addGlobalScope('stage-313-fixture', fn ($query) => $query->where('user_id', $user->id));
    if (Artisan::call('personal-calendar:remind') !== 0 || Artisan::call('personal-calendar:remind') !== 0) {
        throw new RuntimeException('Calendar reminder command failed.');
    }
    $reminders = $user->notifications()->where('type', 'like', 'personal_calendar.%')->get()->keyBy('type');
    if ($user->notifications()->where('type', 'like', 'personal_calendar.%')->count() !== 3
        || $reminders->get('personal_calendar.today')?->data['body'] !== '1 due today · 1 overdue.'
        || $reminders->get('personal_calendar.upcoming')?->data['body'] !== '1 due tomorrow.'
        || $reminders->get('personal_calendar.overdue')?->data['body'] !== '1 unfinished from yesterday.') {
        throw new RuntimeException('Expected three non-duplicate reminders for the synthetic Admin.');
    }
    echo "Scheduler registration and all three reminders verified; the second execution added no duplicates.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging calendar fixture failed ('.$error::class.').'.PHP_EOL);
    exit(1);
}
