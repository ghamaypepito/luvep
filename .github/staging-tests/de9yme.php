<?php

use App\Models\ActivityLog;
use App\Models\CaseFinancePayment;
use App\Models\CasePaymentRefund;
use App\Models\CaseRefundClientEmail;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use App\Notifications\CaseRefundRequested;
use App\Services\CaseRefundAlerts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$run = getenv('QA_RUN');
if (DB::connection()->getDatabaseName() !== 'epathways_staging' || ! preg_match('/^\d+-\d+$/D', $run ?: '') || config('refund_notifications.enabled')) {
    fwrite(STDERR, "Staging email isolation check failed.\n");
    exit(1);
}
$financeEmail = "qa-de9yme-finance-{$run}@example.test";
$devEmail = "qa-de9yme-dev-{$run}@example.test";
$adminEmail = "qa-de9yme-admin-{$run}@example.test";
$client = "qa-de9yme-client-{$run}@example.test";
$name = "QA Refund Review {$run}";
$action = getenv('QA_ACTION');

if ($action === 'cleanup') {
    DB::transaction(function () use ($financeEmail, $devEmail, $adminEmail, $client) {
        if ($lead = Lead::where('email', $client)->where('last_name', 'Case')->first()) {
            $refunds = CasePaymentRefund::whereIn('invoice_document_id', $lead->documents()->pluck('id'));
            ActivityLog::where('entity_type', CasePaymentRefund::class)->whereIn('entity_id', $refunds->pluck('id'))->delete();
            $refunds->delete();
            CaseFinancePayment::where('lead_id', $lead->id)->delete();
            $lead->documents()->delete();
            $lead->deleteQuietly();
        }
        foreach (User::whereIn('email', [$financeEmail, $devEmail, $adminEmail])->get() as $staff) {
            $staff->notifications()->where('type', CaseRefundRequested::class)->delete();
            DB::table('sessions')->where('user_id', $staff->id)->delete();
            $staff->forceFill(['is_active' => false, 'password' => Str::random(64), 'remember_token' => null])->saveQuietly();
            $staff->deleteQuietly();
        }
    });
    echo '{}';
    exit;
}
if ($action === 'setup') {
    $password = Str::random(40);
    $today = now()->toDateString();
    DB::transaction(function () use ($financeEmail, $devEmail, $adminEmail, $client, $name, $password, $run) {
        foreach ([
            [$financeEmail, 'QA Finance', 'finance'],
            [$devEmail, 'QA Dev', 'super_admin'],
            [$adminEmail, 'QA Admin', 'admin'],
        ] as [$email, $accountName, $role]) {
            User::withoutEvents(fn () => User::create([
                'email' => $email, 'name' => $accountName, 'role' => $role, 'password' => $password, 'is_active' => true,
            ]));
        }
        $lead = Lead::withoutEvents(fn () => Lead::create([
            'first_name' => $name, 'last_name' => 'Case', 'email' => $client, 'is_immigration_case' => true,
            'immigration_stage' => 'For Agreement & Invoice',
        ]));
        $invoice = LeadDocument::withoutEvents(fn () => LeadDocument::create([
            'lead_id' => $lead->id, 'original_name' => 'QA refund review.pdf', 'file_path' => "qa-de9yme/{$run}/invoice.pdf",
            'mime' => 'application/pdf', 'size' => 100, 'source' => 'generated', 'source_variant' => 'invoice', 'status' => 'Approved',
            'invoice_number' => "QA-INV-{$lead->id}", 'invoice_total' => 1000, 'notes' => ['engagement_currency' => 'NZD'],
        ]));
        $invoice->invoicePayments()->create([
            'lead_id' => $lead->id, 'amount' => 1000, 'reference' => 'QA ORIGINAL RECEIPT', 'currency' => 'NZD',
            'paid_at' => now()->subDay()->toDateString(), 'finance_verified' => true,
        ]);
    });
    echo json_encode(compact('financeEmail', 'devEmail', 'adminEmail', 'client', 'name', 'password', 'today'), JSON_THROW_ON_ERROR);
    exit;
}

try {
    $lead = Lead::where('email', $client)->sole();
    $invoice = $lead->documents()->sole();
    $refunds = $invoice->paymentRefunds()->orderBy('id')->get();
    $first = $refunds->first();
    $finance = User::where('email', $financeEmail)->sole();
    $dev = User::where('email', $devEmail)->sole();
    $admin = User::where('email', $adminEmail)->sole();
    $productionCc = [config('refund_notifications.to'), ...config('refund_notifications.cc')];
    if ($productionCc !== ['dev@dimmigration.co', 'eireen@dimmigration.co', 'finance@luvep.com', 'dinah@luvep.com']) {
        throw new RuntimeException('Configured production CC addresses differ from the request.');
    }
    $dinahEmail = "qa-de9yme-dinah-{$run}@example.test";
    config([
        'refund_notifications.enabled' => true, 'refund_notifications.to' => $devEmail,
        'refund_notifications.cc' => [$adminEmail, $financeEmail, $dinahEmail], 'mail.default' => 'array',
    ]);
    $transport = Mail::mailer('array')->getSymfonyTransport();
    $alerts = app(CaseRefundAlerts::class);
    $outbox = fn ($refund) => CaseRefundClientEmail::where('case_payment_refund_id', $refund->id);

    if ($action === 'submitted') {
        if ($first->status !== 'requested' || $first->requested_by !== $finance->id || $first->approved_by || $outbox($first)->exists()) {
            throw new RuntimeException('Submission changed approval state or queued a client message.');
        }
        $alerts->deliver($first);
        $alerts->deliver($first->fresh());
        $notification = $dev->notifications()->where('type', CaseRefundRequested::class)->sole();
        if ($notification->data['link'] !== "/admin/refund-requests?refund={$first->id}" || $transport->messages()->count() !== 1
            || $admin->notifications()->where('type', CaseRefundRequested::class)->exists()) {
            throw new RuntimeException('Internal email or Dev-only approval link verification failed.');
        }
        echo json_encode(['first' => $first->id], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($action === 'approved' || $action === 'completed') {
        $event = $action;
        if ($first->approved_by !== $dev->id || ! $first->approved_at
            || $first->status !== ($event === 'approved' ? 'pending' : 'completed')
            || ($event === 'completed' && $first->recorded_by !== $finance->id)) {
            throw new RuntimeException('Approval or Finance transfer does not match the synthetic actors.');
        }
        $update = $outbox($first)->where('event', $event)->sole();
        $alerts->deliverClient($update);
        $alerts->deliverClient($update->fresh());
        $message = $transport->messages()->sole()->getOriginalMessage();
        $address = array_map(fn ($to) => $to->getAddress(), $message->getTo());
        $cc = array_map(fn ($recipient) => $recipient->getAddress(), $message->getCc());
        $expectedCc = $event === 'approved' ? [$devEmail, $adminEmail, $financeEmail, $dinahEmail] : [];
        if ($address !== [$client] || $cc !== $expectedCc || $update->fresh()->status !== 'sent'
            || ! str_contains($message->getTextBody(), 'NZD 250.00')
            || str_contains($message->getTextBody(), 'Synthetic withdrawal for QA')) {
            throw new RuntimeException('Client email attribution, count, or content failed.');
        }
        echo json_encode(['to' => $address, 'cc' => $cc, 'productionCc' => $event === 'approved' ? $productionCc : [],
            'subject' => $message->getSubject(), 'body' => $message->getTextBody()], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($action === 'final') {
        [$first, $declined, $last] = $refunds->values()->all();
        if ($refunds->count() !== 3 || $declined->status !== 'declined' || $declined->declined_by !== $admin->id
            || $outbox($declined)->exists() || $last->amount_cents !== 75000 || $last->approved_by !== $admin->id
            || $last->status !== 'completed' || $last->recorded_by !== $finance->id || $outbox($last)->count() !== 2
            || (float) $invoice->invoicePayments()->sole()->amount !== 1000.0 || $lead->immigration_stage !== 'For Agreement & Invoice') {
            throw new RuntimeException('Decline, released amount, Admin approval, or original receipt verification failed.');
        }
        echo '{}';
        exit;
    }

    throw new RuntimeException('Unknown staging test action.');
} catch (Throwable $error) {
    fwrite(STDERR, $error::class.' at line '.$error->getLine().($error instanceof RuntimeException ? ': '.$error->getMessage() : '').PHP_EOL);
    exit(1);
}
