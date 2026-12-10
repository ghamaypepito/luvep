<?php

use App\Models\Program;
use App\Models\School;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('PROGRAMME_QA_RUN');
$mode = getenv('PROGRAMME_QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin
    || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || !Schema::hasTable('program_school_offerings')
    || !preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);

$title = 'Staging QA MEWYU5 '.$run;
$slug = Str::slug($title);
$email = 'qa-mewyu5-'.$run.'@example.test';
$schools = ['wintec' => 'Wintec', 'yoobee-colleges' => 'Yoobee Colleges'];
$user = fn () => User::where('email', $email)->where('name', $title);
$programme = fn () => Program::where('title', $title)->where('slug', $slug);
try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($user, $programme, $title, $schools) {
            if ($account = $user()->first()) {
                $account->forceFill(['is_active' => false, 'password' => Str::random(56), 'remember_token' => null])->saveQuietly();
                DB::table('sessions')->where('user_id', $account->id)->delete();
            }
            $programme()->delete();
            foreach (School::whereIn('slug', array_keys($schools))->where('description', $title)->get() as $school) {
                if (!Program::where('school_id', $school->id)->exists()
                    && !DB::table('program_school_offerings')->where('school_id', $school->id)->exists()) {
                    $school->delete();
                }
            }
        });
        echo "Staging QA programme removed and QA access disabled.\n";
        exit;
    }
    if ($mode !== 'setup' || User::withTrashed()->where('email', $email)->exists()
        || Program::where('slug', $slug)->exists()) exit(1);

    $password = Str::random(56);
    $providers = DB::transaction(function () use ($title, $email, $password, $schools) {
        $providers = [];
        foreach ($schools as $schoolSlug => $name) {
            $school = School::firstOrCreate(['slug' => $schoolSlug], ['name' => $name, 'description' => $title]);
            $providers[] = ['id' => (string) $school->id, 'name' => $school->name];
        }
        User::withoutEvents(fn () => User::create([
            'name' => $title, 'email' => $email, 'password' => $password,
            'role' => 'education', 'is_active' => true,
        ]));
        return $providers;
    });
    echo json_encode(compact('origin', 'title', 'slug', 'email', 'password', 'providers'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging fixture failed in '.$mode.' ('.$error::class.").\n");
    exit(1);
}
