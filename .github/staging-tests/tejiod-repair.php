<?php

use App\Models\Lead;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Arr;

$mode = getenv('QA_MODE');
if (realpath(getcwd()) !== '/var/www/epathways-production' || ! in_array($mode, ['audit', 'apply'], true)) {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== 'https://luvep.com' || DB::connection()->getDatabaseName() !== 'epathways_production'
    || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Services/Immigration/IntakeUploadChecklist.php'))) {
    exit(1);
}

function auditPlan(): array
{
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
    return [
        'summary' => $summary[0],
        'plan' => $plan,
        'conflicts' => substr_count($audit, 'The linked applicant details conflict with this assessment.'),
        'digest' => hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR)),
    ];
}

try {
    if ($mode === 'audit') {
        $audit = auditPlan();
        echo $audit['summary'].PHP_EOL;
        echo 'Eligible cases: '.count($audit['plan']).PHP_EOL;
        echo 'Applicant conflicts held: '.$audit['conflicts'].PHP_EOL;
        echo 'Verified candidate plan digest: '.$audit['digest'].PHP_EOL;
        exit;
    }

    $expected = (string) getenv('QA_PLAN');
    if (! preg_match('/^[a-f0-9]{64}$/D', $expected)) {
        throw new RuntimeException('An audited plan digest is required.');
    }

    $result = DB::transaction(function () use ($expected) {
        $audit = auditPlan();
        if (! hash_equals($expected, $audit['digest']) || count($audit['plan']) !== 1 || array_sum($audit['plan']) !== 2) {
            throw new RuntimeException('The current candidates differ from the reviewed dry run.');
        }

        $caseId = array_key_first($audit['plan']);
        $case = Lead::immigrationCase()->whereKey($caseId)->lockForUpdate()->firstOrFail();
        $before = $case->documents()->lockForUpdate()->get()->keyBy('id');
        if (Artisan::call('case:repair-assessment-checklist', ['--case' => (string) $caseId, '--apply' => true]) !== 0
            || ! str_contains(Artisan::output(), 'Applied corrections: 2 matched')) {
            throw new RuntimeException('The reviewed case did not produce the two verified corrections.');
        }

        $after = $case->documents()->get()->keyBy('id');
        if ($before->keys()->sort()->values()->all() !== $after->keys()->sort()->values()->all()) {
            throw new RuntimeException('The case document IDs changed.');
        }

        $changed = 0;
        foreach ($before as $id => $original) {
            $updated = $after[$id];
            $ignored = ['checklist_key', 'updated_at'];
            if (Arr::except($original->getAttributes(), $ignored) !== Arr::except($updated->getAttributes(), $ignored)) {
                throw new RuntimeException('A non-checklist document field changed.');
            }
            if ($original->checklist_key !== $updated->checklist_key) {
                $changed++;
            }
        }
        if ($changed !== 2) {
            throw new RuntimeException('The case document changes do not match the dry run.');
        }

        $repeat = auditPlan();
        if ($repeat['plan'] !== [] || $repeat['conflicts'] !== $audit['conflicts']) {
            throw new RuntimeException('The repeat dry run did not verify the repair.');
        }

        return $repeat;
    });

    echo 'Committed 2 verified checklist assignments in 1 case. Original document IDs, file paths, review verdicts, notes and other document fields verified unchanged.'.PHP_EOL;
    echo $result['summary'].PHP_EOL;
    echo 'Applicant conflicts still held: '.$result['conflicts'].PHP_EOL;
} catch (Throwable $error) {
    $detail = $error::class === RuntimeException::class ? $error->getMessage() : $error::class;
    fwrite(STDERR, 'Production repair stopped before commit: '.$detail.PHP_EOL);
    exit(1);
}
