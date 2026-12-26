<?php

use App\Models\Lead;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
$option = getenv('QA_OPTION');
$origin = 'https://staging.epathways.co.nz';
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '') || ! in_array($option, ['A', 'B', 'C', 'D'], true)) {
    exit(1);
}

$email = "qa-6j4rqf-{$run}-".strtolower($option).'@example.test';
$role = $option === 'A' ? 'education' : User::ROLE_LEAD;
$lastName = "Education Flow QA {$run}";

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($email, $role, $lastName) {
            foreach (User::where('email', $email)->where('role', $role)->get() as $user) {
                $user->forceFill(['is_active' => false, 'lead_id' => null, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            DB::table('leads')->where('email', $email)->where('last_name', $lastName)->delete();
        });
        echo "Cleaned up only this run's staging test records.\n";
        exit(0);
    }

    if ($mode !== 'setup' || ! hash_equals((string) getenv('QA_SOURCE_HASH'),
        hash_file('sha256', 'resources/js/components/education/VisaApplicationFlow.jsx'))) {
        throw new RuntimeException('The selected flow component is not deployed.');
    }
    if ($option === 'A') {
        $routes = collect($app['router']->getRoutes()->getRoutes())
            ->map(fn ($route) => $route->uri())
            ->filter(fn ($uri) => str_ends_with($uri, '/visa-application-process'))
            ->values()->all();
        if ($routes !== ['portal/education/visa-application-process']) {
            throw new RuntimeException('Only the Education staff guide should be deployed.');
        }
    }

    $password = Str::random(56);
    if ($option !== 'C') {
        DB::transaction(function () use ($email, $password, $lastName, $role) {
            $lead = $role === User::ROLE_LEAD ? Lead::withoutEvents(fn () => Lead::create([
                'first_name' => 'Synthetic', 'last_name' => $lastName, 'email' => $email,
                'status' => 'School Enrollment', 'education_stage' => 'School Enrolment',
                'tracking_code' => Lead::generateTrackingCode(),
            ])) : null;
            User::withoutEvents(fn () => User::create([
                'name' => $role === 'education' ? 'Education Presentation QA' : 'Synthetic Education Client QA',
                'email' => $email, 'lead_id' => $lead?->id, 'role' => $role,
                'password' => $password, 'is_active' => true,
            ]));
        });
    }
    echo json_encode(compact('origin', 'option', 'email', 'password'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging fixture failed ('.$error::class.' at '.basename($error->getFile()).':'.$error->getLine().').'.PHP_EOL);
    exit(1);
}
