<?php

use App\Models\Program;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || !preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);

$email = 'qa-311-education-'.$run.'@example.test';
$title = 'QA 311 '.$run.' Doctorate in Education';
$revised = $title.' Revised';

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($email, $title, $revised) {
            if ($user = User::where('email', $email)->where('role', 'education')->first()) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            Program::query()->whereIn('title', [$title, $revised])->where('level', 10)->where('category', 'doctorate')->delete();
        });
        echo "Synthetic programme removed and Education test login disabled.\n";
        exit(0);
    }

    $files = ['resources/js/pages/admin/Programs.jsx', 'app/Models/Program.php', 'app/Http/Controllers/ProgramController.php'];
    $hash = hash('sha256', implode('', array_map(fn ($path) => hash_file('sha256', $path), $files)));
    if ($mode !== 'setup' || !hash_equals((string) getenv('PROGRAM_HASH'), $hash)) {
        fwrite(STDERR, "PR 311 programme code could not be verified on staging.\n");
        exit(1);
    }

    $category = DB::selectOne("SHOW COLUMNS FROM programs WHERE Field = 'category'");
    if (! str_contains($category->Type, 'doctorate')) {
        fwrite(STDERR, "The staging programme category migration has not been applied.\n");
        exit(1);
    }

    $password = Str::random(48);
    User::withoutEvents(fn () => User::create([
        'name' => 'Education Programme QA', 'email' => $email, 'password' => $password,
        'role' => 'education', 'is_active' => true,
    ]));
    echo json_encode(compact('origin', 'email', 'password', 'title', 'revised'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging programme fixture failed ('.$error::class.').'.PHP_EOL);
    exit(1);
}
