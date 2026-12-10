<?php

use App\Models\Property;
use App\Models\Tenant;
use App\Support\WeeklyRentCharge;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== 'https://staging.epathways.co.nz'
    || DB::connection()->getDatabaseName() !== 'epathways_staging') exit(1);

$migrations = DB::table('migrations')->whereIn('migration', [
    '2026_12_07_130000_add_property_finance_entry_fields',
    '2026_12_07_130100_add_rent_roll_entry_management',
])->count();
if ((int) $migrations !== 2
    || !Schema::hasColumns('accommodation_properties', ['finance_display_name', 'finance_summary_included', 'finance_summary_archived_at'])
    || !Schema::hasColumns('accommodation_tenants', ['finance_display_name', 'finance_rent_roll_included', 'finance_rent_roll_archived_at'])
    || !Schema::hasColumns(WeeklyRentCharge::RATES, ['tenant_id', 'week_start', 'weekly_rent_nzd', 'weekly_utilities_nzd'])) exit(1);

Property::query()->inPortfolioOrder()->limit(1)->get(['id', 'finance_display_name']);
Tenant::query()->limit(1)->get(['id', 'finance_display_name']);
DB::table(WeeklyRentCharge::RATES)->limit(1)->get();
foreach (['portal.accommodation.finance.weekly-property-summary.entry', 'portal.accommodation.rent-utilities.entry'] as $route) {
    if (!$app->make('router')->has($route)) exit(1);
}
echo "PASS: shared staging has both Finance migrations and responds to the new property, tenant, rate and route checks.\n";
