<?php

use App\Models\ActivityLog;
use App\Models\CaseFinancePayment;
use App\Models\CasePaymentRefund;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use App\Notifications\CaseRefundRequested;
use App\Services\CaseRefundAlerts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$run = getenv('QA_RUN');
if (DB::connection()->getDatabaseName() !== 'epathways_staging' || ! preg_match('/^\d+-\d+$/D', $run ?: '')
    || config('refund_notifications.enabled')) {
    fwrite(STDERR, "Staging environment or email isolation check failed.\n");
    exit(1);
}
$actorEmail = "qa-uaxfwn-actor-{$run}@example.test";
$devEmail = "qa-uaxfwn-dev-{$run}@example.test";
$ccEmails = array_map(fn ($who) => "qa-uaxfwn-{$who}-{$run}@example.test", ['eireen', 'finance', 'dinah']);
$caseEmail = "qa-uaxfwn-case-{$run}@example.test";
$caseName = "QA Refund Alert {$run}";
$action = getenv('QA_ACTION');

if ($action === 'cleanup') {
    DB::transaction(function () use ($actorEmail, $devEmail, $ccEmails, $caseEmail) {
        if ($lead = Lead::where('email', $caseEmail)->where('last_name', 'Case')->first()) {
            $documentIds = $lead->documents()->pluck('id');
            $refunds = CasePaymentRefund::whereIn('invoice_document_id', $documentIds);
            ActivityLog::where('entity_type', CasePaymentRefund::class)->whereIn('entity_id', $refunds->pluck('id'))->delete();
            $refunds->delete();
            CaseFinancePayment::where('lead_id', $lead->id)->delete();
            $lead->documents()->delete();
            $lead->deleteQuietly();
        }
        foreach (User::whereIn('email', [$actorEmail, $devEmail, ...$ccEmails])->get() as $staff) {
            $staff->notifications()->where('type', CaseRefundRequested::class)->delete();
            DB::table('sessions')->where('user_id', $staff->id)->delete();
            $staff->forceFill(['is_active' => false, 'password' => Str::random(64), 'remember_token' => null])->saveQuietly();
            $staff->deleteQuietly();
        }
    });
    echo '{}';
    exit;
}

if ($action === 'verify') {
    $lead = Lead::where('email', $caseEmail)->sole();
    $invoice = $lead->documents()->sole();
    $refund = $invoice->paymentRefunds()->sole();
    $productionTo = config('refund_notifications.to');
    $productionCc = config('refund_notifications.cc');
    if ($productionTo !== 'dev@dimmigration.co'
        || $productionCc !== ['eireen@dimmigration.co', 'finance@luvep.com', 'dinah@luvep.com']
        || $refund->status !== 'pending' || $refund->amount_cents !== 25000
        || $refund->email_alert_status !== 'pending' || $refund->portal_alert_status !== 'pending') {
        throw new RuntimeException('Refund or configured mail routes differ from expectations.');
    }

    // Override this CLI process only. The staging web service cannot send these alerts.
    config([
        'refund_notifications.enabled' => true, 'refund_notifications.to' => $devEmail,
        'refund_notifications.cc' => $ccEmails, 'mail.default' => 'array',
    ]);
    $transport = Mail::mailer('array')->getSymfonyTransport();
    $alerts = app(CaseRefundAlerts::class);
    $alerts->deliver($refund);
    $alerts->deliver($refund->fresh());

    $message = $transport->messages()->sole()->getOriginalMessage();
    $to = array_map(fn ($address) => $address->getAddress(), $message->getTo());
    $cc = array_map(fn ($address) => $address->getAddress(), $message->getCc());
    if ($to !== [$devEmail] || $cc !== $ccEmails) {
        throw new RuntimeException('Captured email To and CC do not match the controlled addresses.');
    }
    $dev = User::where('email', $devEmail)->sole();
    $notification = $dev->notifications()->where('type', CaseRefundRequested::class)->sole();
    $noPortalAlerts = User::whereIn('email', [$actorEmail, ...$ccEmails])->whereHas('notifications', fn ($query) =>
        $query->where('type', CaseRefundRequested::class))->doesntExist();
    if (! $noPortalAlerts || $notification->data['link'] !== "/portal/immigration/cases/{$lead->id}/profile"
        || (float) $invoice->invoicePayments()->sole()->amount !== 1000.0
        || $refund->fresh()->email_alert_status !== 'sent' || $refund->fresh()->portal_alert_status !== 'sent') {
        throw new RuntimeException('Dev-only portal alert, refund status, or original payment check failed.');
    }

    echo json_encode([
        'to' => $to, 'cc' => $cc, 'productionTo' => $productionTo, 'productionCc' => $productionCc,
        'subject' => $message->getSubject(), 'body' => $message->getTextBody(), 'caseReference' => $lead->lead_id ?: 'Case #'.$lead->id,
    ], JSON_THROW_ON_ERROR);
    exit;
}

if ($action !== 'setup') {
    exit(1);
}
$password = Str::random(40);
DB::transaction(function () use ($actorEmail, $devEmail, $ccEmails, $caseEmail, $caseName, $password, $run) {
    foreach ([$actorEmail => 'QA Refund Approver', $devEmail => 'QA Dev', ...array_combine($ccEmails, ['QA Ma’am Ei', 'QA Finance', 'QA Ma’am Dinah'])] as $email => $name) {
        User::withoutEvents(fn () => User::create([
            'name' => $name, 'role' => 'admin', 'email' => $email, 'password' => $password, 'is_active' => true,
        ]));
    }
    $lead = Lead::withoutEvents(fn () => Lead::create([
        'first_name' => $caseName, 'last_name' => 'Case', 'email' => $caseEmail, 'is_immigration_case' => true,
    ]));
    $invoice = LeadDocument::withoutEvents(fn () => LeadDocument::create([
        'lead_id' => $lead->id, 'original_name' => 'QA refund invoice.pdf', 'file_path' => "qa-uaxfwn/{$run}/invoice.pdf",
        'mime' => 'application/pdf', 'size' => 100, 'source' => 'generated', 'source_variant' => 'invoice', 'status' => 'Approved',
        'invoice_number' => "QA-INV-{$lead->id}", 'invoice_total' => 1000, 'notes' => ['engagement_currency' => 'NZD'],
    ]));
    $invoice->invoicePayments()->create([
        'lead_id' => $lead->id, 'amount' => 1000, 'reference' => 'QA ORIGINAL RECEIPT', 'currency' => 'NZD',
        'paid_at' => now()->subDay()->toDateString(), 'finance_verified' => true,
    ]);
});
echo json_encode(compact('actorEmail', 'devEmail', 'ccEmails', 'password', 'caseName'), JSON_THROW_ON_ERROR);
