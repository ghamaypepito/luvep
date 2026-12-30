<?php

use App\Models\{ActivityLog, Lead, LeadDocument, User, VisaType};
use App\Services\Immigration\CaseChecklistService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
$origin = 'https://luvep.com';
if (realpath(getcwd()) !== '/var/www/epathways-production' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_production') exit(1);

$staffEmail = "qa-visa-order-{$run}@example.test";
$caseEmail = "qa-visa-case-{$run}@example.test";
$codes = ["QA-VC-{$run}", "QA-VW-{$run}"];
$primaryName = "QA Accredited Employer Work Visa {$run}";
$otherName = "QA Visitor Checklist {$run}";
$learnerName = "QA-Mononym-{$run}";
$items = [
    ['key' => 'qa_passport', 'category' => 'Identity', 'label' => 'QA Passport', 'hint' => 'Passport copy', 'required' => true],
    ['key' => 'qa_bio', 'category' => 'Identity', 'label' => 'QA Biographical Page', 'hint' => 'Passport biographical page', 'required' => true],
    ['key' => 'qa_photo', 'category' => 'Identity', 'label' => 'QA Face Photo', 'hint' => 'Applicant photo', 'required' => false],
    ['key' => 'qa_employment', 'category' => 'Employment', 'label' => 'QA Employment Letter', 'required' => false],
];

if ($mode === 'cleanup') {
    DB::transaction(function () use ($staffEmail, $caseEmail, $codes, $learnerName) {
        foreach (Lead::withTrashed()->where('email', $caseEmail)->get() as $case) {
            LeadDocument::where('lead_id', $case->id)->delete();
            $case->forceDeleteQuietly();
        }
        foreach (User::withTrashed()->where('email', $staffEmail)->get() as $staff) {
            Lead::withTrashed()->where('first_name', $learnerName)->where('english_converted_by', $staff->id)
                ->get()->each(fn ($learner) => $learner->forceDeleteQuietly());
            ActivityLog::where('user_id', $staff->id)->delete();
            DB::table('sessions')->where('user_id', $staff->id)->delete();
            $staff->forceDeleteQuietly();
        }
        VisaType::withTrashed()->whereIn('code', $codes)->get()->each(fn ($visa) => $visa->forceDeleteQuietly());
    });
    echo "Removed exact synthetic learner, visa, case, document and staff records.\n";
    exit;
}

if (!hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'resources/js/pages/portal/immigration/VisaTypes.jsx'))
    || !hash_equals((string) getenv('QA_ENGLISH_HASH'), hash_file('sha256', 'app/Http/Controllers/Portal/EnglishController.php'))) {
    throw new RuntimeException('Wrong production revision.');
}

if ($mode === 'verify') {
    $primary = VisaType::where('code', $codes[0])->sole();
    $other = VisaType::where('code', $codes[1])->sole();
    $case = Lead::where('email', $caseEmail)->sole();
    $document = LeadDocument::where('lead_id', $case->id)->sole();
    $learner = Lead::where('first_name', $learnerName)->where('is_english_student', true)->sole();
    $checklist = collect(app(CaseChecklistService::class)->withStatuses($case))->keyBy('key');
    $saved = $primary->checklist_items;
    if (array_slice($saved, 0, 4) != [$items[2], $items[1], $items[0], $items[3]]
        || count($saved) !== 5
        || strlen($saved[4]['hint']) !== 1000
        || !str_ends_with($saved[4]['hint'], 'https://example.test/visa-document-guide')
        || $learner->last_name !== '' || $learner->email !== null || $learner->phone !== null
        || $checklist['qa_new_work_document']['category'] !== 'Employment'
        || $checklist['qa_new_work_document']['status'] !== 'not_submitted'
        || $other->checklist_items != $items
        || $document->checklist_key !== 'qa_passport'
        || $checklist['qa_passport']['document_id'] !== $document->id
        || $checklist['qa_photo']['document_id'] !== null) {
        throw new RuntimeException('Checklist order, item metadata, or document association did not match.');
    }
    echo "Verified the name-only learner, 1,000-character helper text containing a URL, saved item order, and the existing document link.\n";
    exit;
}

if ($mode !== 'setup') exit(1);
$password = Str::random(64);
$caseId = DB::transaction(function () use ($staffEmail, $caseEmail, $codes, $primaryName, $otherName, $items, $password) {
    User::withoutEvents(fn () => User::create([
        'name' => 'Learner and Visa Checklist QA', 'email' => $staffEmail, 'role' => User::ROLE_ADMIN, 'is_active' => true, 'password' => $password,
    ]));
    $settings = [
        'consultation_price_nzd' => 250, 'consultation_duration_minutes' => 30,
        'estimated_minutes' => 15, 'icon' => 'Plane', 'active' => false, 'checklist_items' => $items,
    ];
    VisaType::create($settings + ['code' => $codes[0], 'name' => $primaryName, 'category' => 'work']);
    VisaType::create($settings + ['code' => $codes[1], 'name' => $otherName, 'category' => 'visitor']);
    $case = Lead::withoutEvents(fn () => Lead::create([
        'lead_id' => Lead::generateLeadId(), 'first_name' => 'Checklist', 'last_name' => 'QA Applicant',
        'email' => $caseEmail, 'is_immigration_case' => true, 'inz_visa_type' => $primaryName,
    ]));
    LeadDocument::withoutEvents(fn () => LeadDocument::create([
        'lead_id' => $case->id, 'checklist_key' => 'qa_passport',
        'original_name' => 'qa-passport.pdf', 'file_path' => 'private/qa-passport.pdf',
        'mime' => 'application/pdf', 'size' => 120, 'source' => 'upload', 'status' => 'Submitted',
    ]));
    return $case->id;
});
echo json_encode(compact('origin', 'staffEmail', 'password', 'primaryName', 'otherName', 'caseId', 'learnerName'), JSON_THROW_ON_ERROR);
