<?php

use App\Models\ActivityLog;
use App\Models\CaseFinancePayment;
use App\Models\CasePaymentRefund;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-production') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$run = getenv('QA_RUN');
if (DB::connection()->getDatabaseName() !== 'epathways_production' || rtrim(config('app.url'), '/') !== 'https://luvep.com' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}
$email = "qa-vhpfi8-live-staff-{$run}@example.test";
$caseEmail = "qa-vhpfi8-live-case-{$run}@example.test";
$caseName = "QA Live Refund {$run}";
$action = getenv('QA_ACTION');

if ($action !== 'cleanup') {
    $revision = getenv('QA_REFUND_UI_HASH') ?: '';
    if (! preg_match('/^[a-f0-9]{64}$/D', $revision)
        || ! hash_equals($revision, hash_file('sha256', 'resources/js/pages/portal/immigration/Invoice.jsx'))) {
        throw new RuntimeException('The reviewed Payment Summary build is not deployed.');
    }
}


if ($action === 'cleanup') {
    DB::transaction(function () use ($email, $caseEmail) {
        if ($lead = Lead::where('email', $caseEmail)->where('last_name', 'Case')->first()) {
            $documentIds = $lead->documents()->pluck('id');
            $refunds = CasePaymentRefund::whereIn('invoice_document_id', $documentIds);
            ActivityLog::where('entity_type', CasePaymentRefund::class)->whereIn('entity_id', $refunds->pluck('id'))->delete();
            $refunds->delete();
            CaseFinancePayment::where('lead_id', $lead->id)->delete();
            $lead->documents()->delete();
            $lead->deleteQuietly();
        }
        if ($staff = User::where('email', $email)->first()) {
            DB::table('sessions')->where('user_id', $staff->id)->delete();
            $staff->forceFill(['is_active' => false, 'password' => Str::random(64), 'remember_token' => null])->saveQuietly();
            $staff->deleteQuietly();
        }
    });
    echo '{}';
    exit;
}

if ($action === 'verify') {
    $lead = Lead::where('email', $caseEmail)->where('last_name', 'Case')->sole();
    $staff = User::where('email', $email)->sole();
    $invoice = $lead->documents()->sole();
    $receipt = $invoice->invoicePayments()->sole();
    $refunds = $invoice->paymentRefunds()->orderBy('id')->get();
    if ((float) $receipt->amount !== 1000.0 || $receipt->reference !== 'QA ORIGINAL RECEIPT'
        || $receipt->paid_at?->toDateString() !== now()->subDay()->toDateString()
        || $invoice->status !== 'Approved' || $lead->immigration_stage !== 'For Agreement & Invoice'
        || $refunds->pluck('amount_cents')->all() !== [25000, 75000]) {
        throw new RuntimeException('The original payment or refund totals differ from the fixture.');
    }
    foreach ($refunds as $refund) {
        if ($refund->case_payment_id !== $receipt->id || $refund->status !== 'completed'
            || ActivityLog::where('entity_type', CasePaymentRefund::class)->where('entity_id', $refund->id)
                ->where('user_id', $staff->id)->whereIn('action', ['case_refund.approved', 'case_refund.completed'])->count() !== 2) {
            throw new RuntimeException('Refund link, status, or audit verification failed.');
        }
    }
    echo '{}';
    exit;
}

if ($action !== 'setup') {
    exit(1);
}
$password = Str::random(40);
$today = now()->toDateString();
$paidAt = now()->subDay()->toDateString();
DB::transaction(function () use ($email, $password, $caseName, $caseEmail, $run, $paidAt) {
    User::withoutEvents(fn () => User::create([
        'name' => 'QA Live Refund Admin', 'role' => 'admin', 'email' => $email, 'password' => $password, 'is_active' => true,
    ]));
    $lead = Lead::withoutEvents(fn () => Lead::create([
        'first_name' => $caseName, 'last_name' => 'Case', 'email' => $caseEmail, 'is_immigration_case' => true,
        'immigration_stage' => 'For Agreement & Invoice',
    ]));
    $invoice = LeadDocument::withoutEvents(fn () => LeadDocument::create([
        'lead_id' => $lead->id, 'original_name' => 'QA refund invoice.pdf', 'file_path' => "qa-vhpfi8/{$run}/invoice.pdf",
        'mime' => 'application/pdf', 'size' => 100, 'source' => 'generated', 'source_variant' => 'invoice', 'status' => 'Approved',
        'invoice_number' => "QA-INV-{$lead->id}", 'invoice_total' => 1000, 'notes' => ['engagement_currency' => 'NZD'],
    ]));
    $invoice->invoicePayments()->create([
        'lead_id' => $lead->id, 'amount' => 1000, 'reference' => 'QA ORIGINAL RECEIPT', 'currency' => 'NZD',
        'paid_at' => $paidAt, 'finance_verified' => true,
    ]);
});
echo json_encode(compact('email', 'password', 'caseName', 'today','paidAt'), JSON_THROW_ON_ERROR);
