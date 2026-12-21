<?php

use App\Models\AccommodationHomeEnquiry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$isolated = getenv('QA_ISOLATED') === '1';
if (! $isolated && realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$run = getenv('QA_RUN');
$allowedDb = $isolated
    ? $app->environment('testing') && DB::connection()->getDatabaseName() === getcwd().'/database/qa-ulnx7n.sqlite'
    : DB::connection()->getDatabaseName() === 'epathways_staging';
if (! $allowedDb || ! preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);
$email = "qa-ulnx-staff-{$run}@example.test";
if (getenv('QA_ACTION') === 'cleanup') {
    AccommodationHomeEnquiry::where('email', "qa-ulnx-client-{$run}@example.test")->delete();
    if ($user = User::where('email', $email)->first()) {
        DB::table('sessions')->where('user_id', $user->id)->delete();
        $user->forceFill(['is_active' => false, 'password' => Str::random(64), 'remember_token' => null])->saveQuietly();
        $user->deleteQuietly();
    }
    echo '{}';
    exit;
}
if (getenv('QA_ACTION') !== 'setup') exit(1);
$password = Str::random(48);
User::withoutEvents(fn () => User::create(['name' => 'Accommodation QA', 'role' => 'accommodation', 'email' => $email,
    'password' => $password, 'is_active' => true]));
echo json_encode(compact('password'), JSON_THROW_ON_ERROR);
