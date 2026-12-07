<?php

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
$run = getenv('REPORT_QA_RUN');
$mode = getenv('REPORT_QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}
$email = "qa-cisq4t-education-{$run}@example.test";

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($email) {
            $user = User::where('email', $email)->where('role', 'education')->first();
            if ($user) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
        });
        echo "Staging QA account disabled and sessions cleared.\n";
        exit;
    }

    $source = 'resources/js/pages/portal/education/Reports.jsx';
    if ($mode !== 'setup' || ! hash_equals(getenv('REPORT_QA_HASH') ?: '', hash_file('sha256', $source))
        || User::withTrashed()->where('email', $email)->exists()) {
        exit(1);
    }

    $password = Str::random(52);
    (new User)->forceFill([
        'name' => 'Education QA',
        'email' => $email,
        'password' => $password,
        'role' => 'education',
        'is_active' => true,
    ])->saveQuietly();
    echo json_encode(compact('origin', 'email', 'password'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, "Education Reports staging fixture failed (".$error::class.").\n");
    exit(1);
}
