<?php

use App\Models\Property;
use App\Models\User;
use Illuminate\Support\Str;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (config('database.default') !== 'sqlite' || ! str_ends_with(config('database.connections.sqlite.database'), '/p7ajcn-test.sqlite')) {
    exit(1);
}

$email = 'accommodation-p7ajcn@example.test';
$password = Str::random(48);
Property::create(['name' => 'Synthetic QA Property', 'is_active' => true]);
User::withoutEvents(fn () => User::create([
    'name' => 'Synthetic Accommodation Staff', 'email' => $email, 'password' => $password,
    'role' => 'accommodation', 'is_active' => true,
]));
echo json_encode(compact('email', 'password'), JSON_THROW_ON_ERROR);
