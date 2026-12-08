<?php

use App\Models\CalendarEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$origin = 'https://staging.epathways.co.nz';
$run = getenv('CALENDAR_QA_RUN');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}

$email = "qa-gp53bh-{$run}@example.test";
$events = ["QA {$run} · Property inspection", "QA {$run} · Catch-up", "QA {$run} · Overlapping team event"];
$staff = fn () => User::where('email', $email)->where('role', 'accommodation');

try {
    if (getenv('CALENDAR_QA_MODE') === 'cleanup') {
        DB::transaction(function () use ($staff, $events) {
            if ($user = $staff()->first()) {
                CalendarEvent::where('created_by_user_id', $user->id)->whereIn('title', $events)->delete();
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
        });
        echo "Test events cleared and temporary staging access disabled.\n";
        exit;
    }
    if (getenv('CALENDAR_QA_MODE') !== 'setup'
        || ! DB::table('migrations')->where('migration', '2026_12_07_140000_create_accommodation_calendar_event_properties')->exists()
        || ! hash_equals(getenv('CALENDAR_QA_HASH') ?: '', hash_file('sha256', 'app/Http/Controllers/Portal/Accommodation/CalendarController.php'))
        || User::withTrashed()->where('email', $email)->exists()) {
        throw new RuntimeException('Staging build or fixture precondition failed');
    }
    $password = Str::random(56);
    User::withoutEvents(fn () => User::create([
        'name' => 'Accommodation QA', 'email' => $email, 'password' => $password,
        'role' => 'accommodation', 'is_active' => true,
    ]));
    echo json_encode([
        'origin' => $origin, 'email' => $email, 'password' => $password, 'events' => $events,
        'date' => '2026-12-15',
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging Calendar fixture failed ('.$error::class.").\n");
    exit(1);
}
