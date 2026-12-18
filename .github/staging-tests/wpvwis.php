<?php

use App\Models\CalendarEvent;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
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

$email = 'qa-wpvwis-accommodation-'.$run.'@example.test';
$marker = 'TKT-WPVWIS fixture '.$run;
$invalidate = fn () => Cache::forever('accommodation_calendar_version', (int) Cache::get('accommodation_calendar_version', 0) + 1);

try {
    if ($mode === 'cleanup') {
        $count = DB::transaction(function () use ($email, $marker) {
            $user = User::where('email', $email)->where('role', 'accommodation')->first();
            if (! $user) return 0;

            $count = CalendarEvent::withTrashed()->where('created_by_user_id', $user->id)
                ->where('recurrence_rule', null)->where('description', 'like', $marker.': %')->forceDelete();
            $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            return $count;
        });
        $invalidate();
        echo "Removed {$count} synthetic calendar events and disabled the temporary Accommodation login.\n";
        exit(0);
    }

    if ($mode !== 'setup' || !hash_equals((string) getenv('CALENDAR_HASH'), hash_file('sha256', 'resources/js/pages/portal/accommodation/Calendar.jsx'))) {
        fwrite(STDERR, "The expected Calendar.jsx is not deployed on staging.\n");
        exit(1);
    }

    $date = now(CalendarEvent::TIME_ZONE)->addYear()->startOfMonth()->day(18);
    $clock = $date->copy()->setTime(12, 0)->toIso8601String();
    $password = Str::random(48);
    $events = [
        ['Morning property viewing', '09:00', '#047857'],
        ['Room inspection', '10:00', '#1d4ed8'],
        ['Tenant appointment', '11:00', '#7c3aed'],
        ['Key handover', '12:30', '#b45309'],
        ['Inspection follow-up', '14:00', '#be185d'],
        ['Afternoon property viewing', '16:00', '#15803d'],
    ];
    $expected = DB::transaction(function () use ($email, $password, $events, $date, $marker) {
        $user = User::withoutEvents(fn () => User::create([
            'name' => 'Accommodation Calendar QA', 'email' => $email, 'password' => $password,
            'role' => 'accommodation', 'is_active' => true,
        ]));
        $expected = [];
        foreach ($events as [$title, $time, $color]) {
            $start = Carbon::parse($date->toDateString().' '.$time, CalendarEvent::TIME_ZONE)->utc();
            $description = $marker.': '.$title.' details.';
            $location = 'Sample location for '.$title;
            CalendarEvent::create([
                'title' => $title,
                'description' => $description,
                'location' => $location,
                'starts_at' => $start,
                'ends_at' => $start->copy()->addMinutes(30),
                'is_all_day' => false,
                'created_by_user_id' => $user->id,
                'color_hex' => $color,
            ]);
            $expected[] = compact('title', 'time', 'description', 'location');
        }
        return $expected;
    });
    $invalidate();

    echo json_encode(compact('origin', 'email', 'password', 'clock', 'expected'), JSON_THROW_ON_ERROR);
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging calendar fixture failed ('.$error::class.').'.PHP_EOL);
    exit(1);
}
