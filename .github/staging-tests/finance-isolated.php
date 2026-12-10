<?php

use App\Models\Property;
use App\Models\RentPayment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\WeeklyRentCharge;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (getenv('GITHUB_ACTIONS') !== 'true' || config('app.url') !== 'http://127.0.0.1:19083'
    || config('database.default') !== 'sqlite' || config('mail.default') !== 'array') exit(1);

$email = config('modules.accommodation_finance_accounts')[0];
$password = Str::random(40);
$properties = [];
foreach ([['89C Archibald Road', '8', 'Kelston'], ['7/122 Archibald Road', '9', 'Kelston'], ['59B Wintere Road', '10', 'Papatoetoe']] as [$address, $code, $suburb]) {
    $properties[] = Property::createQuietly(['name' => 'Finance QA '.$code,
        'address' => $address, 'code' => $code, 'suburb' => $suburb, 'is_active' => true])->id;
}
$extra = Property::createQuietly(['name' => 'Unlisted QA Property', 'code' => '99', 'is_active' => false])->id;
User::createQuietly(['name' => 'Finance QA', 'role' => 'accommodation', 'email' => $email,
    'password' => $password, 'is_active' => true]);
$current = WeeklyRentCharge::currentWeek();
$previous = Carbon::parse($current)->subWeek()->toDateString();
$next = Carbon::parse($current)->addWeek()->toDateString();
$tenant = Tenant::createQuietly(['property_id' => $properties[1], 'first_name' => 'Finance', 'family_name' => 'QA Tenant',
    'contract_type' => 'fixed_term', 'contract_start' => $previous, 'current_status' => 'active',
    'weekly_rent_nzd' => 350, 'weekly_utilities_nzd' => 40]);
RentPayment::create(['tenant_id' => $tenant->id, 'week_start' => $previous, 'amount_nzd' => 177.25]);
DB::table('accommodation_weekly_property_finances')->insert([
    'property_id' => $properties[1], 'week_start' => $previous, 'category' => 'rent',
    'revenue_nzd' => 187.52, 'cost_nzd' => 24.11, 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
]);
echo json_encode(compact('email', 'password', 'previous', 'next', 'extra'), JSON_THROW_ON_ERROR);
