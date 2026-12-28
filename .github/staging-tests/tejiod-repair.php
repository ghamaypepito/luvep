<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

if (realpath(getcwd()) !== '/var/www/epathways-production' || getenv('QA_MODE') !== 'audit') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== 'https://luvep.com' || DB::connection()->getDatabaseName() !== 'epathways_production'
    || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Services/Immigration/IntakeUploadChecklist.php'))) {
    exit(1);
}

try {
    if (Artisan::call('case:repair-assessment-checklist') !== 0) {
        throw new RuntimeException('Repair dry run failed.');
    }
    $audit = Artisan::output();
    if (! preg_match('/Dry run: (\d+) matched, (\d+) uploads for review, (\d+) cases blocked\./', $audit, $summary)) {
        throw new RuntimeException('Repair dry run did not produce a summary.');
    }
    preg_match_all('/^Case #(\d+): (\{[^\n]+\})$/m', $audit, $rows, PREG_SET_ORDER);
    $plan = [];
    foreach ($rows as [, $case, $json]) {
        $result = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (($result['matched'] ?? 0) > 0) {
            $plan[(int) $case] = (int) $result['matched'];
        }
    }
    ksort($plan);
    if (array_sum($plan) !== (int) $summary[1]) {
        throw new RuntimeException('Dry-run candidate totals do not agree.');
    }
    echo $summary[0].PHP_EOL;
    echo 'Eligible cases: '.count($plan).PHP_EOL;
    echo 'Applicant conflicts held: '.substr_count($audit, 'The linked applicant details conflict with this assessment.').PHP_EOL;
    echo 'Verified candidate plan digest: '.hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR)).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'The production repair audit could not be verified ('.$error::class.').'.PHP_EOL);
    exit(1);
}
