<?php
use App\Models\Property;
use App\Models\User;
use Illuminate\Support\Str;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (config('database.default') !== 'sqlite' || config('app.url') !== 'http://127.0.0.1:18643'
    || !app()->environment('local')) exit(1);
$email = config('accommodation.payment_schedule_editors')[0];
$password = Str::random(48);
User::withoutEvents(fn () => User::create([
    'name' => 'Accommodation QA', 'email' => $email, 'password' => $password,
    'role' => 'accommodation', 'is_active' => true,
]));
$code = 'QA-01';
$property = Property::withoutEvents(fn () => Property::create([
    'name' => 'Staging Test Property', 'address' => 'Staging Test Property', 'code' => $code,
    'is_active' => true, 'total_rooms' => 2, 'rent_single' => 200, 'status' => 'unavailable',
]));
Property::withoutEvents(fn () => Property::create([
    'name' => 'Staging Test Property 2', 'address' => 'Staging Test Property 2', 'code' => 'QA-02',
    'is_active' => true, 'total_rooms' => 2, 'rent_single' => 200, 'status' => 'unavailable',
]));
echo json_encode(['loopback' => 'http://127.0.0.1:18643',
    'id' => $property->id, 'code' => $code, 'email' => $email, 'password' => $password], JSON_THROW_ON_ERROR);
