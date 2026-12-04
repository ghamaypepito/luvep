<?php
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$origin = 'https://staging.epathways.co.nz';
$run = getenv('COMPOSE_QA_RUN');
$mode = getenv('COMPOSE_QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || !preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);

$email = 'qa-compose-new-'.$run.'@example.test';
try {
    if ($mode === 'cleanup') {
        $user = User::where('email', $email)->first();
        if ($user) {
            $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        echo "The temporary staging admin was disabled.\n";
        exit;
    }
    if ($mode !== 'setup' || User::withTrashed()->where('email', $email)->exists()) exit(1);
    $path = 'resources/js/components/email/ComposeView.jsx';
    if (!hash_equals(getenv('COMPOSE_QA_EXPECTED_HASH') ?: '', hash_file('sha256', $path))) {
        fwrite(STDERR, "Staging Compose source differs from the selected deployed revision.\n");
        exit(1);
    }
    $password = Str::random(48);
    User::createQuietly(['name' => 'Staging Compose QA', 'email' => $email,
        'password' => $password, 'role' => 'admin', 'is_active' => true]);
    echo json_encode(compact('origin', 'email', 'password'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, "Compose staging fixture {$mode} failed (".$error::class.").\n");
    exit(1);
}
