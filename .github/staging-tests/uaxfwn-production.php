<?php

use App\Models\ActivityLog;
use App\Models\CaseFinancePayment;
use App\Models\CasePaymentRefund;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use App\Notifications\CaseRefundRequested;
use App\Services\CaseRefundAlerts;
use App\Services\CaseRefundService;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-production') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$run = getenv('QA_RUN');
if (DB::connection()->getDatabaseName() !== 'epathways_production' || rtrim(config('app.url'), '/') !== 'https://luvep.com'
    || ! preg_match('/^\d+$/D', $run ?: '') || ! config('refund_notifications.enabled')) {
    fwrite(STDERR, "Production refund notification environment verification failed.\n");
    exit(1);
}

$to = 'dev@dimmigration.co';
$cc = ['eireen@dimmigration.co', 'finance@luvep.com', 'dinah@luvep.com'];
if (config('refund_notifications.to') !== $to || config('refund_notifications.cc') !== $cc) {
    throw new RuntimeException('Configured routing differs from the authorized recipients.');
}
$dev = User::where('is_active', true)->whereRaw('LOWER(email) = ?', [$to])->sole();
$caseReference = "QA-UAXFWN-{$run}";
$caseEmail = "qa-uaxfwn-live-case-{$run}@example.test";
$staffEmail = "qa-uaxfwn-live-approver-{$run}@example.test";
$subject = "Refund request pending — {$caseReference}";
$path = null;
$result = ['case' => $caseReference, 'subject' => $subject];
$created = false;

try {
    [$lead, $actor, $invoice, $receipt] = DB::transaction(function () use ($caseEmail, $staffEmail, $caseReference) {
        if (Lead::where('email', $caseEmail)->exists() || User::where('email', $staffEmail)->exists()) {
            throw new RuntimeException('This production test already has records. No new test email was attempted.');
        }
        $actor = User::withoutEvents(fn () => User::create([
            'name' => 'QA Refund Approval Test', 'email' => $staffEmail, 'role' => 'finance',
            'password' => Str::random(64), 'is_active' => true,
        ]));
        $lead = Lead::withoutEvents(fn () => Lead::create([
            'lead_id' => $caseReference, 'first_name' => 'Synthetic production test', 'last_name' => 'Refund alert',
            'email' => $caseEmail, 'is_immigration_case' => true,
        ]));
        $invoice = LeadDocument::withoutEvents(fn () => LeadDocument::create([
            'lead_id' => $lead->id, 'original_name' => 'Synthetic refund alert invoice.pdf', 'file_path' => 'qa/'.$caseReference.'/invoice.pdf',
            'mime' => 'application/pdf', 'size' => 100, 'source' => 'generated', 'source_variant' => 'invoice',
            'status' => 'Approved', 'invoice_total' => 100, 'invoice_number' => $caseReference.'-INV', 'notes' => ['engagement_currency' => 'NZD'],
        ]));
        $receipt = $invoice->invoicePayments()->create([
            'lead_id' => $lead->id, 'amount' => 100, 'currency' => 'NZD', 'finance_verified' => true,
            'paid_at' => now()->subDay()->toDateString(), 'reference' => 'QA ONLY — original synthetic receipt',
        ]);

        return [$lead, $actor, $invoice, $receipt];
    });
    $created = true;
    $path = "/portal/immigration/cases/{$lead->id}/profile";
    Event::listen(MessageSent::class, function (MessageSent $event) use (&$result, $subject) {
        $message = $event->sent->getOriginalMessage();
        if ($message->getSubject() !== $subject) {
            return;
        }
        $result['to'] = array_map(fn ($address) => $address->getAddress(), $message->getTo());
        $result['cc'] = array_map(fn ($address) => $address->getAddress(), $message->getCc());
        $result['provider_message_id'] = $event->sent->getMessageId();
        $result['send_count'] = ($result['send_count'] ?? 0) + 1;
    });

    $refunds = app(CaseRefundService::class);
    if (! $refunds->canManage($actor)) {
        throw new RuntimeException('Synthetic Finance account cannot approve refunds.');
    }
    $data = [
        'invoice_id' => $invoice->id, 'receipt' => 'case:'.$receipt->id, 'currency' => 'NZD', 'amount' => '25.00',
        'request_key' => (string) Str::uuid(),
        'reason' => 'Production test only. Please disregard this notice. No transfer is required.',
    ];
    $refund = $refunds->reserve($actor, $lead, $data);
    if ($refunds->reserve($actor, $lead, $data)->id !== $refund->id || $invoice->paymentRefunds()->count() !== 1) {
        throw new RuntimeException('Repeat submission created a second test refund.');
    }

    // Run the same per-refund worker as the schedule, scoped to this synthetic record.
    $alerts = app(CaseRefundAlerts::class);
    $alerts->deliver($refund);
    $alerts->deliver($refund->fresh());
    $refund->refresh();
    $portal = DB::table('notifications')->where('type', CaseRefundRequested::class)->where('data->link', $path)->get();
    $result['portal_alert_count'] = $portal->count();
    $result['only_dev_portal_alert'] = $portal->count() === 1 && (int) $portal->first()->notifiable_id === $dev->id
        && $portal->first()->notifiable_type === $dev->getMorphClass();
    $result['refund_status'] = $refund->status;
    $result['original_receipt_intact'] = (float) $receipt->fresh()->amount === 100.0 && $receipt->fresh()->finance_verified;
    $result['email_alert_status'] = $refund->email_alert_status;
    $result['mail_headers_verified'] = ($result['to'] ?? []) === [$to] && ($result['cc'] ?? []) === $cc && ($result['send_count'] ?? 0) === 1;

    $apiKey = config('services.brevo.sms_key');
    $status = array_fill_keys([$to, ...$cc], 'unconfirmed');
    if ($refund->email_alert_status === 'sent' && $apiKey) {
        $client = Http::withHeaders(['api-key' => $apiKey])->acceptJson()->timeout(12);
        $messageIds = [];
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            foreach ($status as $email => $current) {
                if (in_array($current, ['delivered', 'blocked', 'invalid', 'hardbounce', 'error'], true)) {
                    continue;
                }
                try {
                    if (! isset($messageIds[$email])) {
                        $logs = $client->get('https://api.brevo.com/v3/smtp/emails', ['email' => $email, 'limit' => 25]);
                        if ($logs->failed()) {
                            $result['provider_log_http_status'] = $logs->status();
                        }
                        $matched = collect($logs->json('transactionalEmails', []))->first(fn ($row) => ($row['subject'] ?? '') === $subject);
                        $messageIds[$email] = $matched['messageId'] ?? null;
                    }
                    $messageId = $messageIds[$email] ?? $result['provider_message_id'] ?? null;
                    if (! $messageId) {
                        continue;
                    }
                    $events = $client->get('https://api.brevo.com/v3/smtp/statistics/events', [
                        'messageId' => $messageId, 'email' => $email, 'days' => 2, 'limit' => 30,
                    ]);
                    if ($events->failed()) {
                        $result['provider_event_http_status'] = $events->status();
                    }
                    $types = collect($events->json('events', []))
                        ->filter(fn ($row) => strcasecmp($row['email'] ?? '', $email) === 0)
                        ->pluck('event')->map(fn ($value) => strtolower($value));
                    foreach (['delivered', 'blocked', 'invalid', 'hardbounce', 'error', 'deferred', 'softbounce', 'sent', 'request'] as $event) {
                        if ($types->contains($event)) {
                            $status[$email] = $event;
                            break;
                        }
                    }
                } catch (Throwable $error) {
                    $result['provider_lookup_error'] = $error::class;
                }
            }
            if (collect($status)->every(fn ($state) => in_array($state, ['delivered', 'blocked', 'invalid', 'hardbounce', 'error'], true))
                || in_array($result['provider_event_http_status'] ?? null, [401, 403], true)
                || in_array($result['provider_log_http_status'] ?? null, [401, 403], true)) {
                break;
            }
            if ($attempt < 10) {
                sleep(12);
            }
        }
    } elseif (! $apiKey) {
        $result['provider_lookup_error'] = 'Brevo API credential unavailable';
    }
    $result['delivery'] = $status;
} catch (Throwable $error) {
    $result['verification_error'] = $error::class.' at line '.$error->getLine();
} finally {
    if ($created) {
        DB::transaction(function () use ($lead, $actor, $invoice, $path) {
            if ($path) {
                DB::table('notifications')->where('type', CaseRefundRequested::class)->where('data->link', $path)->delete();
            }
            $refunds = CasePaymentRefund::where('invoice_document_id', $invoice->id);
            ActivityLog::where('entity_type', CasePaymentRefund::class)->whereIn('entity_id', $refunds->pluck('id'))->delete();
            $refunds->delete();
            CaseFinancePayment::where('lead_id', $lead->id)->delete();
            $invoice->deleteQuietly();
            $lead->deleteQuietly();
            $actor->deleteQuietly();
        });
        $result['synthetic_records_cleaned_up'] = true;
    }
}

echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
if (isset($result['verification_error']) || ! ($result['only_dev_portal_alert'] ?? false)
    || ! ($result['original_receipt_intact'] ?? false) || ! ($result['mail_headers_verified'] ?? false)
    || ! collect($result['delivery'] ?? [null])->every(fn ($status) => $status === 'delivered')) {
    exit(1);
}
