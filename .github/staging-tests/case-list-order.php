<?php

use App\Models\Lead;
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
$run = getenv('CASE_ORDER_QA_RUN');
$mode = getenv('CASE_ORDER_QA_MODE');
if (rtrim((string) config('app.url'), '/') !== $origin
    || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    fwrite(STDERR, "Could not verify the staging database or test run ID.\n");
    exit(1);
}

$marker = "QA-9SM5Y9-{$run}";
$email = "qa-case-order-{$run}@example.test";
$cases = fn () => Lead::withTrashed()->where('lead_id', 'like', $marker.'-%')->where('last_name', $marker);

try {
    if ($mode === 'cleanup') {
        User::where('email', $email)->first()?->forceFill([
            'is_active' => false, 'remember_token' => null, 'password' => Str::random(56),
        ])->saveQuietly();
        $count = Lead::withoutEvents(fn () => $cases()->forceDelete());
        echo "Removed {$count} synthetic cases and disabled the temporary staging admin.\n";
        exit;
    }

    if ($mode !== 'setup' || $cases()->exists() || User::withTrashed()->where('email', $email)->exists()) {
        throw new RuntimeException('Unexpected mode or fixture already exists.');
    }

    $password = Str::random(48);
    $firstStages = ['For Assessment', 'Endorsed', 'For Agreement & Invoice', 'Agreement Sent', 'Agreement Signed', 'Invoice Paid'];
    $stages = [...$firstStages, ...array_values(array_diff(Lead::IMMIGRATION_STAGES, $firstStages))];
    $fixtureStages = [...$firstStages, 'Request to Lodge', 'Visa Lodged', 'Withdrawn'];
    $countries = ['Zimbabwe', 'Australia', 'Canada', 'Denmark', 'New Zealand', 'Belgium'];
    $visas = ['Work Visa', 'Accredited Employer Work Visa', 'Visitor Visa', 'Resident Visa', 'Student Visa', 'Partner Work Visa'];
    $priorities = ['urgent', null, 'high', 'done', 'low', 'medium'];
    $fixture = DB::transaction(function () use ($email, $password, $marker, $fixtureStages, $countries, $visas, $priorities) {
        $staff = User::withoutEvents(fn () => User::create([
            'name' => 'Staging Case List QA', 'email' => $email, 'password' => $password,
            'role' => 'admin', 'is_active' => true,
        ]));
        $rows = [];
        for ($index = 0; $index < 36; $index++) {
            $reference = $marker.'-'.sprintf('%02d', $index + 1);
            $name = 'Sample '.chr(65 + ((35 - $index) % 26)).sprintf('%02d', $index);
            $activity = '2026-'.sprintf('%02d', 8 + ($index % 5)).'-'.sprintf('%02d', 1 + $index % 28).' 03:00:00';
            $owner = $index % 4 === 0 ? $staff->id : null;
            $id = DB::table('leads')->insertGetId([
                'lead_id' => $reference, 'first_name' => $name, 'last_name' => $marker,
                'is_immigration_case' => true, 'tracking_code' => 'QA-'.Str::upper(Str::random(12)),
                'immigration_stage' => $fixtureStages[$index % count($fixtureStages)],
                'immigration_priority' => $priorities[$index % count($priorities)],
                'inz_visa_type' => $visas[($index * 5) % count($visas)],
                'residence_country' => $countries[($index + 2) % count($countries)],
                'current_owner_id' => $owner,
                'created_at' => $activity,
                'updated_at' => $activity,
                'last_activity_at' => $activity,
            ]);
            $rows[] = ['id' => $id, 'reference' => $reference, 'owner' => $owner];
        }

        return $rows;
    });

    echo json_encode([
        'origin' => $origin, 'marker' => $marker, 'email' => $email, 'password' => $password,
        'rows' => $fixture, 'stages' => $stages,
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Case list staging fixture failed in '.$mode.' ('.$exception::class.").\n");
    exit(1);
}
