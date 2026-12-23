<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\CaseFinancePayment;
use App\Models\CasePaymentRefund;
use App\Models\CaseRefundClientEmail;
use App\Models\FinancePayment;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class CaseRefundService
{
    public function __construct(private PaymentProofService $proofs) {}

    public function canManage(User $user): bool
    {
        return $this->proofs->canReview($user) && ! request()->attributes->has('user_view_actor');
    }

    public function canApprove(User $user): bool
    {
        return $this->canManage($user)
            && ($user->isAdmin() || strcasecmp((string) $user->email, (string) config('refund_notifications.to')) === 0);
    }

    public function details(Lead $lead, string $currency): array
    {
        $invoices = PaymentProofService::invoiceQuery($lead)
            ->with(['invoicePayments.proofReviews', 'receivable.payments', 'paymentRefunds.requester', 'paymentRefunds.approver', 'paymentRefunds.recorder', 'paymentRefunds.decliner'])
            ->get()->filter(fn (LeadDocument $invoice) => $this->proofs->currency($invoice) === $currency);

        $refunds = $invoices->flatMap->paymentRefunds;
        $receipts = $invoices->flatMap(fn (LeadDocument $invoice) =>
            $this->proofs->confirmedRefundReceipts($invoice)->map(function ($receipt) use ($invoice, $refunds) {
                $key = $receipt instanceof FinancePayment ? 'ledger:'.$receipt->id : 'case:'.$receipt->id;
                $used = $refunds->filter(fn (CasePaymentRefund $refund) =>
                    $this->receiptKey($refund) === $key && in_array($refund->status, CasePaymentRefund::RESERVED, true))->sum('amount_cents');

                return [
                    'key' => $key, 'invoice_id' => $invoice->id, 'invoice_number' => $invoice->invoice_number ?: $invoice->original_name,
                    'amount' => (float) $receipt->amount, 'available' => max(0, $this->cents($receipt->amount) - $used) / 100,
                    'reference' => $receipt->reference,
                ];
            }))->filter(fn (array $receipt) => $receipt['available'] > 0)->values();

        return [
            'receipts' => $receipts,
            'refunds' => $refunds->sortByDesc('id')->values()->map(fn (CasePaymentRefund $refund) => [
                'id' => $refund->id, 'amount' => $refund->amount_cents / 100, 'status' => $refund->status,
                'reason' => $refund->reason, 'invoice_number' => $invoices->firstWhere('id', $refund->invoice_document_id)?->invoice_number,
                'receipt' => $this->receiptKey($refund), 'approved_by' => $refund->approver?->name, 'recorded_by' => $refund->recorder?->name,
                'requested_by' => $refund->requester?->name, 'requested_on' => $refund->created_at->toDateString(),
                'approved_on' => ($refund->approved_at ?? ($refund->requested_by === null && $refund->status !== CasePaymentRefund::REQUESTED ? $refund->created_at : null))?->toDateString(),
                'refunded_on' => $refund->refunded_on?->toDateString(),
                'declined_by' => $refund->decliner?->name, 'declined_on' => $refund->declined_at?->toDateString(), 'decline_reason' => $refund->decline_reason,
                'transfer_reference' => $refund->transfer_reference,
                'proof_url' => $refund->proof_path ? "/clients/{$lead->id}/payment-refunds/{$refund->id}/proof" : null,
            ]),
            'today' => now()->toDateString(),
        ];
    }

    public function reserve(User $user, Lead $lead, array $input): CasePaymentRefund
    {
        return DB::transaction(function () use ($user, $lead, $input) {
            Lead::whereKey($lead->id)->lockForUpdate()->firstOrFail();
            $invoice = PaymentProofService::invoiceQuery($lead)->lockForUpdate()->findOrFail($input['invoice_id']);
            [$source, $id] = explode(':', $input['receipt'], 2);
            $column = $source === 'ledger' ? 'ledger_payment_id' : 'case_payment_id';
            $model = $source === 'ledger' ? FinancePayment::class : CaseFinancePayment::class;

            // Lock the original receipt before checking reservations, including those on other invoices.
            $receipt = $model::whereKey($id)->lockForUpdate()->first();
            $amount = $this->cents($input['amount']);
            $currency = $this->proofs->currency($invoice);
            $reason = trim($input['reason']);
            $existing = CasePaymentRefund::where('request_key', $input['request_key'])->first();
            if ($existing) {
                if ($existing->invoice_document_id === $invoice->id && (int) $existing->{$column} === (int) $id
                    && ($existing->requested_by ?? $existing->approved_by) === $user->id && $existing->amount_cents === $amount && $existing->reason === $reason) {
                    return $existing;
                }
                throw ValidationException::withMessages(['request_key' => 'This refund request was already used. Refresh before submitting.']);
            }

            if (! $receipt || $currency !== $input['currency']
                || ! $this->proofs->confirmedRefundReceipts($invoice)->contains(fn ($candidate) => $candidate->is($receipt))) {
                throw ValidationException::withMessages(['receipt' => 'Select a confirmed payment linked to this invoice in its recorded currency.']);
            }

            // Use a locking read so a concurrent request cannot reserve the same cents.
            $reserved = CasePaymentRefund::where($column, $receipt->id)->whereIn('status', CasePaymentRefund::RESERVED)
                ->lockForUpdate()->get(['amount_cents'])->sum('amount_cents');
            if ($amount <= 0 || $amount > $this->cents($receipt->amount) - $reserved) {
                throw ValidationException::withMessages(['amount' => 'The refund exceeds the available confirmed payment amount.']);
            }

            $refund = CasePaymentRefund::create([
                'invoice_document_id' => $invoice->id, $column => $receipt->id, 'request_key' => $input['request_key'],
                'amount_cents' => $amount, 'currency' => $currency, 'status' => CasePaymentRefund::REQUESTED, 'reason' => $reason,
                'requested_by' => $user->id, 'email_alert_status' => 'pending', 'portal_alert_status' => 'pending',
            ]);
            $this->audit($refund, 'requested');

            return $refund;
        });
    }

    public function approve(User $user, CasePaymentRefund $refund): void
    {
        abort_unless($this->canApprove($user), 403);

        DB::transaction(function () use ($user, $refund) {
            $locked = CasePaymentRefund::lockForUpdate()->findOrFail($refund->id);
            if ($locked->status === CasePaymentRefund::PENDING) {
                return;
            }
            if ($locked->status !== CasePaymentRefund::REQUESTED) {
                throw ValidationException::withMessages(['refund' => 'This refund is no longer awaiting approval.']);
            }

            $locked->update([
                'status' => CasePaymentRefund::PENDING, 'approved_by' => $user->id, 'approved_at' => now(),
            ]);
            $this->audit($locked, 'approved');
            $this->queueClientEmail($locked, 'approved');
        });
    }

    public function decline(User $user, CasePaymentRefund $refund, string $reason): void
    {
        abort_unless($this->canApprove($user), 403);

        DB::transaction(function () use ($user, $refund, $reason) {
            $locked = CasePaymentRefund::lockForUpdate()->findOrFail($refund->id);
            if ($locked->status === CasePaymentRefund::DECLINED && $locked->declined_by === $user->id
                && $locked->decline_reason === $reason) {
                return;
            }
            if ($locked->status !== CasePaymentRefund::REQUESTED) {
                throw ValidationException::withMessages(['refund' => 'This refund is no longer awaiting approval.']);
            }

            $locked->update([
                'status' => CasePaymentRefund::DECLINED, 'declined_by' => $user->id, 'declined_at' => now(), 'decline_reason' => $reason,
            ]);
            $this->audit($locked, 'declined');
        });
    }

    public function complete(User $user, CasePaymentRefund $refund, array $input): void
    {
        $proof = $input['proof'] ?? null;
        $path = null;

        try {
            DB::transaction(function () use ($user, $refund, $input, $proof, &$path) {
                $column = $refund->case_payment_id ? 'case_payment_id' : 'ledger_payment_id';
                $model = $refund->case_payment_id ? CaseFinancePayment::class : FinancePayment::class;
                $model::whereKey($refund->{$column})->lockForUpdate()->firstOrFail();
                $locked = CasePaymentRefund::lockForUpdate()->findOrFail($refund->id);
                $reference = filled($input['transfer_reference'] ?? null) ? trim($input['transfer_reference']) : null;
                $key = $reference ? 'r:'.hash('sha256', mb_strtolower($reference)) : 'f:'.hash_file('sha256', $proof->getRealPath());

                if ($locked->status === 'completed' && $locked->evidence_key === $key
                    && $locked->refunded_on?->toDateString() === $input['refunded_on']) {
                    return;
                }
                if ($locked->status === CasePaymentRefund::REQUESTED) {
                    throw ValidationException::withMessages(['refund' => 'Dev or an Admin must approve this refund before the transfer can be recorded.']);
                }
                if ($locked->status !== CasePaymentRefund::PENDING) {
                    throw ValidationException::withMessages(['refund' => 'This refund is no longer pending.']);
                }
                if (CasePaymentRefund::where($column, $locked->{$column})->where('evidence_key', $key)->lockForUpdate()->first()) {
                    throw ValidationException::withMessages(['transfer_reference' => 'This refund evidence is already recorded for the payment.']);
                }
                $path = $proof?->store('case-refunds', 'local');
                if ($proof && ! $path) {
                    throw ValidationException::withMessages(['proof' => 'Could not save the refund proof.']);
                }

                $locked->update([
                    'status' => 'completed', 'recorded_by' => $user->id, 'refunded_on' => $input['refunded_on'],
                    'transfer_reference' => $reference, 'proof_path' => $path, 'evidence_key' => $key,
                ]);
                $this->audit($locked, 'completed');
                $this->queueClientEmail($locked, 'completed');
            });
        } catch (Throwable $error) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $error;
        }
    }

    private function queueClientEmail(CasePaymentRefund $refund, string $event): void
    {
        $address = trim((string) $refund->invoice->lead?->email);
        $recipient = filter_var($address, FILTER_VALIDATE_EMAIL) ?: null;
        CaseRefundClientEmail::create([
            'case_payment_refund_id' => $refund->id, 'event' => $event,
            'recipient' => $recipient, 'status' => $recipient ? 'pending' : 'unavailable',
        ]);
    }

    private function cents($value): int
    {
        return (int) round((float) $value * 100);
    }

    private function receiptKey(CasePaymentRefund $refund): string
    {
        return $refund->case_payment_id ? 'case:'.$refund->case_payment_id : 'ledger:'.$refund->ledger_payment_id;
    }

    private function audit(CasePaymentRefund $refund, string $event): void
    {
        ActivityLog::record('case_refund.'.$event, [
            'entity_type' => CasePaymentRefund::class, 'entity_id' => $refund->id,
            'properties' => [
                'invoice_id' => $refund->invoice_document_id, 'receipt' => $this->receiptKey($refund),
                'amount_cents' => $refund->amount_cents, 'currency' => $refund->currency, 'reason' => $refund->reason,
                'decline_reason' => $refund->decline_reason,
                'refunded_on' => $refund->refunded_on?->toDateString(), 'has_proof' => (bool) $refund->proof_path,
            ],
        ]);
    }
}
