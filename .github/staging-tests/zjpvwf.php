<?php

use App\Models\{CaseInvoiceDraft, Lead, User, VisaType};
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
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

$code = "ZJPVWF-{$run}";
$staffEmail = "qa-zjpvwf-staging-staff-{$run}@example.test";
$adviserEmail = "qa-zjpvwf-staging-adviser-{$run}@example.test";
$clientEmail = "qa-zjpvwf-staging-client-{$run}@example.test";
$familyEmail = "qa-zjpvwf-staging-family-{$run}@example.test";
try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($code, $staffEmail, $adviserEmail, $clientEmail, $familyEmail) {
            foreach (Lead::withTrashed()->whereIn('email', [$clientEmail, $familyEmail])->get() as $case) {
                CaseInvoiceDraft::where('lead_id', $case->id)->delete();
                $case->dependents()->delete();
                $case->forceDeleteQuietly();
            }
            VisaType::where('code', $code)->first()?->forceDeleteQuietly();
            User::whereIn('email', [$staffEmail, $adviserEmail])->get()->each(function (User $user) {
                DB::table('sessions')->where('user_id', $user->id)->delete();
                $user->forceDeleteQuietly();
            });
        });
        exit;
    }
    if ($mode !== 'setup' || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'resources/views/invoices/tax-invoice.blade.php'))) {
        throw new RuntimeException('Wrong staging release.');
    }

    $fixture = DB::transaction(function () use ($code, $staffEmail, $adviserEmail, $clientEmail, $familyEmail, $origin) {
        $password = Str::random(64);
        User::withoutEvents(fn () => User::create([
            'name' => 'Invoice QA Administrator', 'email' => $staffEmail,
            'password' => $password, 'role' => User::ROLE_ADMIN, 'is_active' => true,
        ]));
        $adviser = User::withoutEvents(fn () => User::create([
            'name' => 'Invoice QA Adviser', 'email' => $adviserEmail, 'password' => Str::random(64),
            'role' => User::ROLE_IMMIGRATION_ADVISER, 'is_active' => true,
            'iaa_licence_number' => 'QA'.$code, 'iaa_licence_expiry' => now()->addYear(),
        ]));
        $visa = VisaType::create([
            'code' => $code, 'name' => "GST QA Work Visa {$code}", 'active' => false,
            'professional_fees' => 1800, 'inz_application_fee' => 1630,
        ]);
        $case = Lead::withoutEvents(fn () => Lead::create([
            'lead_id' => Lead::generateLeadId(), 'first_name' => 'Invoice QA', 'last_name' => 'Example',
            'email' => $clientEmail, 'is_immigration_case' => true, 'inz_visa_type' => $visa->name,
        ]));
        $case->forceFill(['principal_fee_override' => 1800, 'principal_disbursement_override' => 1630])->saveQuietly();
        $family = Lead::withoutEvents(fn () => Lead::create([
            'lead_id' => Lead::generateLeadId(), 'first_name' => 'Family QA', 'last_name' => 'Example',
            'email' => $familyEmail, 'is_immigration_case' => true, 'inz_visa_type' => $visa->name,
        ]));
        $family->forceFill(['principal_fee_override' => 1800, 'principal_disbursement_override' => 1630])->saveQuietly();
        $family->dependents()->create([
            'relationship' => 'partner', 'first_name' => 'Partner QA', 'family_name' => 'Example',
            'visa_type_id' => $visa->id, 'in_agreement' => true, 'fee_override' => 1800, 'disbursement_override' => 1630,
        ]);
        return compact('origin', 'staffEmail', 'password', 'code')
            + ['caseId' => $case->id, 'caseReference' => $case->lead_id, 'adviserId' => $adviser->id, 'familyId' => $family->id];
    });
    echo json_encode($fixture, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging fixture error: '.$error::class.' at line '.$error->getLine().PHP_EOL);
    exit(1);
}
