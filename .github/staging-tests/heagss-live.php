<?php

use App\Models\{AccommodationAgreement, ActivityLog, Property, Tenant, User};
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
$origin = 'https://luvep.com';
if (realpath(getcwd()) !== '/var/www/epathways-production' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_production') exit(1);

$staffEmail = "qa-heagss-{$run}@example.test";
$slug = "qa-heagss-{$run}";
$propertyName = "HEAGSS Test Property {$run}";
if ($mode === 'cleanup') {
    DB::transaction(function () use ($slug, $staffEmail) {
        if ($property = Property::where('slug', $slug)->first()) {
            AccommodationAgreement::where('property_id', $property->id)->delete();
            Tenant::withTrashed()->where('property_id', $property->id)->get()->each(fn ($tenant) => $tenant->forceDeleteQuietly());
            $property->deleteQuietly();
        }
        if ($staff = User::where('email', $staffEmail)->first()) {
            ActivityLog::where('user_id', $staff->id)->delete();
            DB::table('sessions')->where('user_id', $staff->id)->delete();
            $staff->forceDeleteQuietly();
        }
    });
    echo "Synthetic tenancy, property, agreement and staff fixtures removed.\n";
    exit;
}

if ($mode !== 'setup' || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Models/Tenant.php'))) {
    throw new RuntimeException('Wrong production release.');
}
$password = Str::random(64);
$date = now('Pacific/Auckland')->toDateString();
$fixture = DB::transaction(function () use ($password, $date, $staffEmail, $slug, $propertyName) {
    User::withoutEvents(fn () => User::create(['name' => 'Accommodation QA', 'email' => $staffEmail,
        'role' => 'accommodation', 'is_active' => true, 'password' => $password]));
    $property = Property::withoutEvents(fn () => Property::create([
        'name' => $propertyName, 'slug' => $slug, 'is_active' => true, 'total_rooms' => 2,
        'rental_mode' => 'per_room', 'room_type' => 'single', 'bed_type' => 'single',
        'bathroom_type' => 'shared', 'status' => 'unavailable', 'rent_single' => 200,
    ]));
    $rooms = collect(['Room A', 'Room B'])->map(fn ($name) => ['id' => (string) Str::uuid(), 'name' => $name, 'hold' => false])->all();
    $property->forceFill(['room_register' => $rooms])->saveQuietly();
    $records = [];
    foreach (['Vacating QA', 'Remaining QA'] as $index => $firstName) {
        $tenant = Tenant::withoutEvents(fn () => Tenant::create([
            'property_id' => $property->id, 'first_name' => $firstName, 'family_name' => 'Example',
            'contract_type' => 'fixed_term', 'current_status' => 'active', 'contract_start' => $date,
            'contract_end' => now('Pacific/Auckland')->addYear()->toDateString(),
            'weekly_rent_nzd' => 200, 'assigned_room_ids' => [$rooms[$index]['id']],
        ]));
        $agreement = AccommodationAgreement::create([
            'tenant_id' => $tenant->id, 'property_id' => $property->id, 'client_name' => "{$firstName} Example {$slug}",
            'property_address' => $propertyName, 'agreement_type' => 'standard_flatmate', 'status' => 'signed',
            'signed_at' => now(), 'data' => ['tenancy' => ['commence_date' => $date]],
        ]);
        $records[] = ['tenant' => $tenant->id, 'agreement' => $agreement->id, 'name' => $agreement->client_name];
    }
    return $records;
});
echo json_encode(compact('origin', 'staffEmail', 'password', 'date', 'propertyName', 'fixture'), JSON_THROW_ON_ERROR);
