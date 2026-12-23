<?php

use App\Http\Controllers\CaseRefundController;
use App\Http\Controllers\CaseRefundVerificationController;
use App\Models\ActivityLog;
use App\Models\CasePaymentRefund;
use App\Models\CaseRefundClientEmail;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use App\Services\CaseRefundAlerts;
use App\Services\CaseRefundService;
use Illuminate\Http\Request;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

if (realpath(getcwd()) !== '/var/www/epathways-production') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$run = getenv('QA_RUN');
if (DB::connection()->getDatabaseName() !== 'epathways_production'
    || rtrim(config('app.url'), '/') !== 'https://luvep.com'
    || ! preg_match('/^\d+$/D', $run ?: '')
    || ! config('refund_notifications.enabled')) {
    fwrite(STDERR, "Production guard failed.\n");
    exit(1);
}

// Change the mailer only inside this CLI process. Keep the real recipient configuration.
config(['mail.default' => 'array']);
$transport = Mail::mailer()->getSymfonyTransport();
if (! $transport instanceof ArrayTransport || DB::transactionLevel() !== 0) {
    fwrite(STDERR, "Test mail or transaction isolation failed.\n");
    exit(1);
}

function check(bool $condition, string $failure): void
{
    if (! $condition) throw new RuntimeException($failure);
}

function requestAs(User $actor, string $path, array $data = []): Request
{
    Auth::setUser($actor);
    $request = Request::create($path, 'POST', $data);
    $request->setUserResolver(fn () => $actor);

    return $request;
}

$client = "qa-de9yme-live-{$run}@example.test";
$userEmails = ["qa-de9yme-finance-{$run}@example.test", "qa-de9yme-dev-{$run}@example.test", "qa-de9yme-admin-{$run}@example.test"];
$result = [];
DB::beginTransaction();
try {
    $refunds = app(CaseRefundService::class);
    $clientActions = app(CaseRefundController::class);
    $reviewActions = app(CaseRefundVerificationController::class);
    $alerts = app(CaseRefundAlerts::class);
    $configuredDev = User::whereRaw('LOWER(email) = ?', [config('refund_notifications.to')])->where('is_active', true)->sole();
    check($refunds->canApprove($configuredDev), 'Configured Dev portal account cannot approve.');
    [$finance, $dev, $admin] = array_map(fn ($email, $role) => User::withoutEvents(fn () => User::create([
        'name' => "QA Refund {$role}", 'email' => $email, 'role' => $role, 'password' => Str::random(64), 'is_active' => true,
    ])), $userEmails, ['finance', 'super_admin', 'admin']);

    $lead = Lead::withoutEvents(fn () => Lead::create([
        'first_name' => 'Synthetic refund verification', 'last_name' => 'QA', 'email' => $client,
        'lead_id' => "QA-DE9YME-{$run}", 'is_immigration_case' => true, 'immigration_stage' => 'For Agreement & Invoice',
    ]));
    $invoice = LeadDocument::withoutEvents(fn () => LeadDocument::create([
        'lead_id' => $lead->id, 'original_name' => 'QA refund.pdf', 'file_path' => "qa-de9yme/{$run}.pdf", 'mime' => 'application/pdf',
        'size' => 10, 'source' => 'generated', 'source_variant' => 'invoice', 'status' => 'Approved',
        'invoice_number' => "QA-DE9YME-{$run}", 'invoice_total' => 1000, 'notes' => ['engagement_currency' => 'NZD'],
    ]));
    $receipt = $invoice->invoicePayments()->create([
        'lead_id' => $lead->id, 'amount' => 1000, 'paid_at' => now()->subDay()->toDateString(), 'currency' => 'NZD',
        'reference' => 'QA original', 'finance_verified' => true,
    ])->refresh();
    $original = $receipt->getRawOriginal();
    $endpoint = "/clients/{$lead->id}/payment-refunds";
    $submit = function (string $amount) use ($clientActions, $finance, $lead, $invoice, $receipt, $endpoint, $refunds) {
        $data = [
            'invoice_id' => $invoice->id, 'receipt' => 'case:'.$receipt->id, 'amount' => $amount,
            'currency' => 'NZD', 'request_key' => (string) Str::uuid(), 'reason' => 'Synthetic test only.',
        ];
        $response = $clientActions->store(requestAs($finance, $endpoint, $data), $lead, $refunds);
        $id = $response->getData()->id;
        $retry = $clientActions->store(requestAs($finance, $endpoint, $data), $lead, $refunds);
        $refund = CasePaymentRefund::findOrFail($id);
        check($response->getStatusCode() === 201 && $retry->getData()->id === $id && $refund->status === 'requested'
            && $refund->requested_by === $finance->id && $refund->approved_by === null
            && ! CaseRefundClientEmail::where('case_payment_refund_id', $id)->exists(), 'Submission or duplicate request check failed.');

        return $refund;
    };

    $first = $submit('250.00');
    try {
        $reviewActions->approve(requestAs($finance, "/admin/refund-requests/{$first->id}/approve"), $first, $refunds);
        throw new RuntimeException('Finance approval should have been blocked.');
    } catch (HttpException $error) {
        check($error->getStatusCode() === 403, 'Finance approval returned the wrong authorization status.');
    }
    $transfer = ['refunded_on' => now()->toDateString(), 'transfer_reference' => 'QA transfer one'];
    try {
        $clientActions->complete(requestAs($finance, "$endpoint/{$first->id}/complete", $transfer), $lead, $first, $refunds);
        throw new RuntimeException('Pre-approval completion should have been blocked.');
    } catch (ValidationException $error) {
        check(isset($error->errors()['refund']), 'Pre-approval completion returned an unexpected error.');
    }

    foreach ([[$admin, '500.00'], [$dev, '750.00']] as [$reviewer, $amount]) {
        $declined = $submit($amount);
        $decision = requestAs($reviewer, "/admin/refund-requests/{$declined->id}/decline", ['reason' => 'Synthetic decline']);
        $reviewActions->decline($decision, $declined, $refunds);
        $reviewActions->decline($decision, $declined, $refunds);
        check($declined->fresh()->status === 'declined' && $declined->fresh()->declined_by === $reviewer->id
            && ! CaseRefundClientEmail::where('case_payment_refund_id', $declined->id)->exists()
            && ActivityLog::where('entity_type', CasePaymentRefund::class)->where('entity_id', $declined->id)
                ->where('action', 'case_refund.declined')->count() === 1, 'Decline, audit, or duplicate check failed.');
    }

    // The two declined reservations must have released the balance for this request.
    $second = $submit('750.00');
    foreach ([[$first, $dev], [$second, $admin]] as [$refund, $reviewer]) {
        $decision = requestAs($reviewer, "/admin/refund-requests/{$refund->id}/approve");
        $reviewActions->approve($decision, $refund, $refunds);
        $reviewActions->approve($decision, $refund, $refunds);
        $saved = $refund->fresh();
        check($saved->status === 'pending' && $saved->approved_by === $reviewer->id && $saved->approved_at !== null,
            'Approval or reviewer audit fields failed.');
    }

    foreach ([[$first, $transfer], [$second, array_replace($transfer, ['transfer_reference' => 'QA transfer two'])]] as [$refund, $fields]) {
        $path = "$endpoint/{$refund->id}/complete";
        check($clientActions->complete(requestAs($finance, $path, $fields), $lead, $refund, $refunds)->getStatusCode() === 204,
            'Finance completion failed.');
        $clientActions->complete(requestAs($finance, $path, $fields), $lead, $refund, $refunds);
        check($refund->fresh()->status === 'completed' && $refund->fresh()->recorded_by === $finance->id,
            'Finance completion or recorder audit fields failed.');
    }

    $mailRows = CaseRefundClientEmail::whereIn('case_payment_refund_id', [$first->id, $second->id])->orderBy('id')->get();
    check($mailRows->count() === 4 && $mailRows->where('event', 'approved')->count() === 2 && $mailRows->where('event', 'completed')->count() === 2,
        'A decision or retry produced an unexpected client email count.');
    foreach ($mailRows as $mailRow) {
        $alerts->deliverClient($mailRow);
        $alerts->deliverClient($mailRow->fresh());
        check($mailRow->fresh()->status === 'sent', 'In-memory mail capture failed.');
    }

    $approvedCc = ['dev@dimmigration.co', 'eireen@dimmigration.co', 'finance@luvep.com', 'dinah@luvep.com'];
    $captured = $transport->messages()->values();
    check($captured->count() === 4, 'Unexpected email count.');
    foreach ($mailRows as $i => $mailRow) {
        $message = $captured[$i]->getOriginalMessage();
        $to = array_map(fn ($address) => $address->getAddress(), $message->getTo());
        $cc = array_map(fn ($address) => $address->getAddress(), $message->getCc());
        $expectedAmount = $mailRow->case_payment_refund_id === $first->id ? 'NZD 250.00' : 'NZD 750.00';
        check($to === [$client] && $cc === ($mailRow->event === 'approved' ? $approvedCc : [])
            && str_contains($message->getTextBody(), $expectedAmount) && ! str_contains($message->getTextBody(), 'Synthetic test only.'),
            'Client amount, addresses, or disclosed details differ from the expected message.');
        if ($mailRow->event === 'completed') {
            check(str_contains($message->getTextBody(), now()->toFormattedDateString()), 'Completion email omitted the transfer date.');
        }
        $result[$mailRow->event] = ['to' => $to, 'cc' => $cc, 'subject' => $message->getSubject()];
    }
    check($receipt->fresh()->getRawOriginal() === $original && $lead->fresh()->immigration_stage === 'For Agreement & Invoice',
        'Original receipt or case stage changed.');
    $result['verified'] = 'Finance submission, Dev and Admin approvals and declines, partial and full refund completion, exact email routing, and duplicate safeguards';
} catch (Throwable $error) {
    $result['error'] = $error::class.' at line '.$error->getLine();
    if (get_class($error) === RuntimeException::class) $result['error'] .= ': '.$error->getMessage();
} finally {
    DB::rollBack();
}

$result['rolled_back'] = ! Lead::where('email', $client)->exists() && ! User::whereIn('email', $userEmails)->exists();
$result['outbound_mail'] = false;
echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
exit(isset($result['error']) || ! $result['rolled_back'] ? 1 : 0);
