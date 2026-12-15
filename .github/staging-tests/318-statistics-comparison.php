<?php

use App\Models\Lead;
use App\Models\User;
use App\Services\Reports\ImmigrationVisaStatistics;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}

$source = "qa-318-{$run}";
$email = "{$source}@example.test";
$role = User::ROLE_IMMIGRATION_MANAGER;

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($source, $email, $role) {
            foreach (User::where('email', $email)->where('role', $role)->get() as $user) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            Lead::withoutEvents(fn () => Lead::where('source', $source)->where('last_name', 'Statistics QA Fixture')
                ->get()->each->forceDelete());
        });
        echo "Temporary login disabled and synthetic statistics cases removed.\n";
        exit(0);
    }

    if ($mode !== 'setup' || ! hash_equals((string) getenv('QA_SOURCE_HASH'),
        hash_file('sha256', 'resources/js/components/immigration/VisaStatistics.jsx'))) {
        throw new RuntimeException('The expected Statistics component is not deployed.');
    }

    $password = Str::random(56);
    $baseline = DB::transaction(function () use ($source, $email, $role, $password) {
        $baseline = app(ImmigrationVisaStatistics::class)->forDashboard()['years'];
        User::withoutEvents(fn () => User::create([
            'name' => 'Visa Statistics QA Manager', 'email' => $email, 'password' => $password, 'role' => $role, 'is_active' => true,
        ]));

        $cases = [
            ['Approved Visa', '2025-01-31', '2026-11-01'],
            ['Decline Visa', '2024-06-01', '2024-06-30'],
            ['Decline Visa', '2026-11-15', '2026-11-20'],
            ['Approved Visa', '2026-02-05', '2026-12-01'],
            ['Visa Lodged', '2026-11-30', null],
            ['Visa Lodged', null, '2026-11-22'],
        ];
        foreach ($cases as [$stage, $lodgedOn, $effectiveOn]) {
            Lead::withoutEvents(fn () => Lead::create([
                'first_name' => 'Visa', 'last_name' => 'Statistics QA Fixture', 'source' => $source,
                'is_immigration_case' => true, 'immigration_stage' => $stage, 'inz_lodged_at' => $lodgedOn,
                'stage_history' => $effectiveOn ? [[
                    'department' => 'immigration', 'stage' => $stage,
                    'at' => now()->toIso8601String(), 'effective_on' => $effectiveOn,
                ]] : null,
            ]));
        }

        return $baseline;
    });

    echo json_encode(compact('origin', 'email', 'password', 'baseline'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Statistics staging fixture failed ('.$error::class.').'.PHP_EOL);
    exit(1);
}
