<?php

use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use App\Models\VisaType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$run = getenv('QA_RUN');
$origin = 'https://staging.epathways.co.nz';
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')
    || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Services/Immigration/InvoiceGenerator.php'))
    || ! hash_equals((string) getenv('QA_UI_HASH'), hash_file('sha256', 'resources/js/pages/portal/immigration/Engagement.jsx'))) {
    fwrite(STDERR, "Unexpected staging database, URL, or revision.\n");
    exit(1);
}

$staffEmail = "kcjqyp-staff-{$run}@example.test";
$adviserEmail = "kcjqyp-adviser-{$run}@example.test";
$caseEmails = [
    "kcjqyp-unconfigured-{$run}@example.test",
    "kcjqyp-other-visa-{$run}@example.test",
    "kcjqyp-zero-{$run}@example.test",
    "kcjqyp-billable-{$run}@example.test",
];
$visaCode = 'qa-kcjqyp-'.$run;
try {
    if (getenv('QA_MODE') === 'ready') {
        echo '[]';
        exit;
    }
    if (getenv('QA_MODE') === 'cleanup') {
        $leads = Lead::whereIn('email', $caseEmails)->where('lead_id', 'like', 'QA-KCJQYP-%')->get();
        foreach (LeadDocument::whereIn('lead_id', $leads->pluck('id'))->get() as $document) {
            Storage::disk('local')->delete($document->file_path);
            $document->delete();
        }
        Lead::whereIn('id', $leads->pluck('id'))->delete();
        VisaType::whereIn('code', [$visaCode, $visaCode.'-2'])->delete();
        User::whereIn('email', [$staffEmail, $adviserEmail])->update([
            'is_active' => false, 'remember_token' => null, 'password' => bcrypt(Str::random(48)),
        ]);
        echo '[]';
        exit;
    }

    if (getenv('QA_MODE') !== 'setup') {
        throw new RuntimeException('Unknown test mode.');
    }

    $result = DB::transaction(function () use ($staffEmail, $adviserEmail, $caseEmails, $visaCode) {
        $password = Str::random(48);
        User::withoutEvents(fn () => User::create([
            'name' => 'Engagement Staging QA', 'email' => $staffEmail, 'password' => $password,
            'role' => User::ROLE_ADMIN, 'is_active' => true,
        ]));
        $adviser = User::withoutEvents(fn () => User::create([
            'name' => 'Staging QA Adviser', 'email' => $adviserEmail, 'password' => Str::random(48),
            'role' => User::ROLE_IMMIGRATION_ADVISER, 'is_active' => true,
            'iaa_licence_number' => 'TEST'.Str::upper(Str::random(8)), 'iaa_licence_expiry' => now()->addYear(),
        ]));
        $transfer = VisaType::create([
            'code' => $visaCode, 'name' => 'Transfer eVisa to New Passport (Staging QA)', 'active' => false,
        ]);
        $visitor = VisaType::create([
            'code' => $visaCode.'-2', 'name' => 'General Visitor Visa (Staging QA)', 'active' => false,
        ]);
        $cases = [];
        $fixtures = [
            ['Unconfigured Transfer', $transfer, null, null, '0.00'],
            ['Unconfigured Visitor', $visitor, null, null, '0.00'],
            ['Explicit Zero', $transfer, 0, 0, '0.00'],
            ['Billable Fee', $visitor, 125, 55, '180.00'],
        ];
        foreach ($caseEmails as $index => $email) {
            [$first, $visa, $fee, $disbursement, $total] = $fixtures[$index];
            $lead = Lead::withoutEvents(fn () => Lead::create([
                'lead_id' => 'QA-KCJQYP-'.Str::upper(Str::random(12)), 'source' => 'manual',
                'first_name' => $first, 'last_name' => 'Staging Applicant', 'email' => $email,
                'inz_visa_type' => $visa->name, 'is_immigration_case' => true,
                'residence_country' => 'New Zealand',
            ]));
            $lead->forceFill([
                'principal_fee_override' => $fee,
                'principal_disbursement_override' => $disbursement,
            ])->saveQuietly();
            $cases[] = [
                'id' => $lead->id, 'name' => $first.' Staging Applicant', 'visa' => $visa->name,
                'fee' => number_format($fee ?? 0, 2, '.', ''),
                'disbursement' => number_format($disbursement ?? 0, 2, '.', ''),
                'unconfigured' => $fee === null, 'total' => $total,
            ];
        }
        return ['email' => $staffEmail, 'password' => $password, 'adviser' => $adviser->id, 'cases' => $cases];
    });
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Invoice staging fixture failed at line '.$error->getLine().': '.get_class($error)."\n");
    exit(1);
}
