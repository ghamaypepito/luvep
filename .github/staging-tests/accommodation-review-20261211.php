<?php

use App\Services\Accommodation\RoomInventory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== 'https://staging.epathways.co.nz'
    || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || !RoomInventory::tenantTrackingAvailable()) {
    exit(1);
}
$summary = RoomInventory::dashboard();
foreach (['properties', 'rooms', 'households', 'active_agreements', 'occupied', 'vacant', 'unverified_properties'] as $key) {
    if (!is_numeric($summary[$key] ?? null) || $summary[$key] < 0) {
        exit(1);
    }
}
if ($summary['occupied'] + $summary['vacant'] + $summary['unavailable'] > $summary['rooms']) {
    exit(1);
}
echo 'Staging room inventory and dashboard aggregates passed the read-only check.'.PHP_EOL;
echo 'Room accounting has '.($summary['properties'] > 0 ? 'property records for the smoke check.' : 'no active property records on staging.').PHP_EOL;

if (!Schema::hasTable('accommodation_dtr_tasks')) {
    exit(1);
}
$members = count(array_unique(array_filter(config('accommodation.shared_dtr_members', []))));
echo 'Staging shared DTR schema is installed. Configured member count: '.$members.'.'.PHP_EOL;
