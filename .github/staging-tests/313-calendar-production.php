<?php

use App\Http\Controllers\Admin\PersonalCalendarController;
use App\Models\PersonalCalendarTask;
use App\Models\User;
use App\Support\NotificationFormatter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-production') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$marker = json_decode(file_get_contents('.deployment-source.json'), true, flags: JSON_THROW_ON_ERROR);
if (rtrim(config('app.url'), '/') !== 'https://luvep.com'
    || $marker['commit'] !== getenv('EXPECTED_RELEASE')
    || ! hash_equals((string) getenv('EXPECTED_CALENDAR_HASH'), hash_file('sha256', 'resources/js/pages/admin/PersonalCalendar.jsx'))) {
    fwrite(STDERR, "Production release or calendar source did not match.\n");
    exit(1);
}

// Exercise the deployed controller and command with an isolated, uncommitted account.
// Never run a global reminder pass or leave test data in the live database.
DB::beginTransaction();
try {
    $admin = User::withoutEvents(fn () => User::create([
        'name' => 'Transactional Calendar QA',
        'email' => 'calendar-qa-'.Str::random(16).'@example.test',
        'password' => Str::random(60),
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]));
    $today = now(PersonalCalendarTask::TIMEZONE)->toImmutable();
    $yesterday = $today->subDay()->toDateString();
    $tomorrow = $today->addDay()->toDateString();
    foreach ([$yesterday, $today->toDateString(), $tomorrow] as $date) {
        PersonalCalendarTask::create(['user_id' => $admin->id, 'title' => 'QA calendar task '.$date, 'due_on' => $date]);
    }
    PersonalCalendarTask::create([
        'user_id' => $admin->id, 'title' => 'QA completed task',
        'due_on' => $today->toDateString(), 'completed_at' => now(),
    ]);

    $request = Request::create('/admin/my-task-calendar', server: ['HTTP_X_INERTIA' => 'true']);
    $request->setUserResolver(fn () => $admin);
    $response = app(PersonalCalendarController::class)->index($request)->toResponse($request);
    $page = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    $agenda = $page['props']['agenda'] ?? [];
    if ($page['component'] !== 'admin/PersonalCalendar' || array_column($agenda, 'due_on') !== [$yesterday, $today->toDateString()]) {
        throw new RuntimeException('The live calendar agenda did not preserve the overdue task date.');
    }
    if (Artisan::call('schedule:list') !== 0 || ! str_contains(Artisan::output(), 'personal-calendar:remind')) {
        throw new RuntimeException('The live scheduler is missing the calendar command.');
    }

    PersonalCalendarTask::addGlobalScope('production-calendar-qa', fn ($query) => $query->where('user_id', $admin->id));
    if (Artisan::call('personal-calendar:remind') !== 0 || Artisan::call('personal-calendar:remind') !== 0) {
        throw new RuntimeException('The live reminder command did not complete successfully.');
    }
    $notices = $admin->notifications()->get()->map(fn ($note) => NotificationFormatter::format($note->toArray(), $admin))->keyBy('type');
    if ($notices->count() !== 3
        || $notices->get('personal_calendar.upcoming')['body'] !== '1 due tomorrow.'
        || $notices->get('personal_calendar.upcoming')['url'] !== '/admin/my-task-calendar?day='.$tomorrow
        || $notices->get('personal_calendar.today')['body'] !== '1 due today · 1 overdue.'
        || $notices->get('personal_calendar.overdue')['body'] !== '1 unfinished from yesterday.') {
        throw new RuntimeException('Live reminder output did not match the expected three notifications.');
    }
    echo "Live release, calendar carry-over, scheduler registration, all three formatted notifications and retry deduplication verified.\n";
} finally {
    DB::rollBack();
    echo "Rolled back all synthetic records. No real staff reminders were triggered.\n";
}
