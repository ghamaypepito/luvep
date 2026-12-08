<?php

use App\Models\CalendarEvent;
use App\Models\Property;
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

$email = "qa-zvpx3o-{$run}@example.test";
$timed = "Staging test {$run} · Property inspection";
$allDay = "Staging test {$run} · All-day inspection";
$staff = fn () => User::where('email', $email)->where('role', 'accommodation');
$propertyNames = ['29 Vazey Way (staging test)', '31 Vazey Way (staging test)'];
$propertyCodes = ["QA-ZVPX3O-{$run}-1", "QA-ZVPX3O-{$run}-2"];

try {
    if (getenv('CALENDAR_QA_MODE') === 'cleanup') {
        DB::transaction(function () use ($staff, $timed, $allDay, $propertyNames, $propertyCodes) {
            if ($user = $staff()->first()) {
                CalendarEvent::where('created_by_user_id', $user->id)->whereIn('title', [$timed, $allDay])->delete();
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            foreach ($propertyCodes as $index => $code) {
                Property::withoutEvents(fn () => Property::where('code', $code)->where('name', $propertyNames[$index])->delete());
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
    DB::transaction(function () use ($email, $password, $propertyNames, $propertyCodes) {
        User::withoutEvents(fn () => User::create([
            'name' => 'Accommodation QA', 'email' => $email, 'password' => $password,
            'role' => 'accommodation', 'is_active' => true,
        ]));
        foreach ($propertyNames as $index => $name) {
            Property::withoutEvents(fn () => Property::create([
                'name' => $name, 'address' => $name, 'code' => $propertyCodes[$index],
                'is_active' => true, 'total_rooms' => 1, 'rent_single' => 0, 'status' => 'unavailable',
            ]));
        }
    });
    echo json_encode([
        'origin' => $origin, 'email' => $email, 'password' => $password, 'timed' => $timed, 'allDay' => $allDay,
        'date' => now('Pacific/Auckland')->addDays(2)->toDateString(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging Calendar fixture failed ('.$error::class.").\n");
    exit(1);
}
