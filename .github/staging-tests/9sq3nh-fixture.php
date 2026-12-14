<?php

use App\Models\Lead;
use App\Models\User;
use App\Services\Reports\ReportPeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (! app()->isLocal() || DB::getDriverName() !== 'sqlite'
    || DB::connection()->getDatabaseName() !== getenv('RUNNER_TEMP').'/follow-ups.sqlite') {
    exit(1);
}
$email = 'immigration-follow-up-qa@example.test';
$password = Str::random(48);
User::withoutEvents(fn () => User::create([
    'name' => 'Immigration QA Manager', 'email' => $email, 'password' => $password,
    'role' => User::ROLE_IMMIGRATION_MANAGER, 'is_active' => true,
]));
$lead = Lead::withoutEvents(fn () => Lead::create([
    'first_name' => 'Follow-up', 'last_name' => 'QA Fixture', 'status' => 'New Leads',
]));
$leadId = $lead->id;
$activityDate = now(ReportPeriod::TIMEZONE)->subDay()->toDateString();
echo json_encode(compact('email', 'password', 'leadId', 'activityDate'), JSON_THROW_ON_ERROR);
