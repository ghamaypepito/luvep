<?php

use App\Models\{Lead, User};
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$run = getenv('QA_RUN');
$origin = 'https://staging.epathways.co.nz';
if (realpath(getcwd()) !== '/var/www/epathways-staging' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging') {
    exit(1);
}

$staffEmail = "qa-rwjj7q-staff-{$run}@example.test";
$caseEmails = array_map(fn ($type) => "qa-rwjj7q-{$type}-{$run}@example.test", ['empty', 'recognized', 'legacy']);
try {
    if (getenv('QA_MODE') === 'cleanup') {
        DB::transaction(function () use ($staffEmail, $caseEmails) {
            foreach (Lead::withTrashed()->whereIn('email', $caseEmails)->get() as $case) {
                DB::table('case_audit_views')->where('lead_id', $case->id)->delete();
                $case->forceDeleteQuietly();
            }
            if ($staff = User::where('email', $staffEmail)->first()) {
                DB::table('sessions')->where('user_id', $staff->id)->delete();
                $staff->forceDeleteQuietly();
            }
        });
        exit;
    }
    if (getenv('QA_MODE') !== 'setup'
        || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Http/Controllers/Immigration/CaseProfileController.php'))) {
        throw new RuntimeException('Wrong staging release.');
    }

    $fixture = DB::transaction(function () use ($origin, $staffEmail, $caseEmails) {
        $password = Str::random(64);
        User::withoutEvents(fn () => User::create([
            'name' => 'Case Geography QA', 'email' => $staffEmail, 'password' => $password,
            'role' => 'immigration', 'is_active' => true,
        ]));
        $cases = [];
        foreach ([[null, null], ['iNDIAN', 'NEW   ZEALAND'], ['Legacy nationality', 'Undetermined']] as $index => [$nationality, $country]) {
            $cases[] = Lead::withoutEvents(fn () => Lead::create([
                'lead_id' => Lead::generateLeadId(), 'first_name' => 'Dropdown', 'last_name' => 'QA',
                'email' => $caseEmails[$index], 'is_immigration_case' => true, 'inz_visa_type' => 'Visitor Visa',
                'citizenship' => $nationality, 'residence_country' => $country,
            ]))->id;
        }

        return compact('origin', 'staffEmail', 'password', 'cases');
    });
    echo json_encode($fixture, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging fixture error: '.$error::class.' at line '.$error->getLine().PHP_EOL);
    exit(1);
}
