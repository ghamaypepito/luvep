<?php

use App\Http\Controllers\Immigration\CaseProfileController;
use App\Models\Lead;
use App\Services\Immigration\CaseChecklistService;
use App\Services\Immigration\CaseSubmittedAssessments;
use Illuminate\Support\Facades\DB;

if (realpath(getcwd()) !== '/var/www/epathways-production') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (DB::connection()->getDatabaseName() !== 'epathways_production'
    || rtrim(config('app.url'), '/') !== 'https://luvep.com') exit(1);

DB::statement('SET TRANSACTION READ ONLY');
DB::beginTransaction();
try {
    $legacy = new ReflectionMethod(CaseProfileController::class, 'resolveSubmittedVif');
    $controller = app(CaseProfileController::class);
    $checklist = app(CaseChecklistService::class);
    $resolver = new CaseSubmittedAssessments;
    $stats = ['cases_scanned' => 0, 'verified_forms' => 0, 'missing_from_documents_before' => 0,
        'missing_by_type' => [], 'matching_checklists_without_upload' => 0, 'cases_for_staff_review' => 0];
    $sample = null;
    foreach (Lead::immigrationCase()->lazyById(250) as $case) {
        $stats['cases_scanned']++;
        $proposed = $resolver->forCase($case, $checklist);
        $stats['cases_for_staff_review'] += (int) $proposed['review'];
        if (! $proposed['forms']) continue;

        $item = collect($checklist->withStatuses($case))
            ->first(fn ($i) => preg_match('/visa information form/i', $i['label']));
        $before = $item ? $legacy->invoke($controller, $case) : null;
        $stats['verified_forms'] += count($proposed['forms']);
        $stats['matching_checklists_without_upload'] += (int) ($item && $item['document_id'] === null && $proposed['matching']);
        foreach ($proposed['forms'] as $form) {
            if ($before && $before['type'] === $form['type'] && $before['id'] === $form['id']) continue;
            $stats['missing_from_documents_before']++;
            $stats['missing_by_type'][$form['type']] = 1 + ($stats['missing_by_type'][$form['type']] ?? 0);
        }
        if ($case->id === 1168 && $case->lead_id === 'REG-6AC247B353ABE') {
            $sample = [
                'existing_preview' => (bool) $before,
                'free_source_on_same_case' => collect($proposed['forms'])->contains(fn ($v) => $v['type'] === 'free' && $v['id'] === $case->id),
                'matching_checklist_form' => (bool) $proposed['matching'],
            ];
        }
    }
    echo json_encode(['counts' => $stats, 'reported_example' => $sample], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'Read-only audit failed: '.$e::class.' at line '.$e->getLine().PHP_EOL);
    exit(1);
} finally {
    DB::rollBack();
}
