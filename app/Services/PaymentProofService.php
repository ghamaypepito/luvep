<?php

namespace App\Services;

use App\Jobs\SendLeadFollowupEmail;
use App\Models\ActivityLog;
use App\Models\CaseFinancePayment;
use App\Models\CaseFinancial;
use App\Models\FinancePayment;
use App\Models\FinanceReceivable;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\PaymentProofReview;
use App\Models\User;
use App\Services\Finance\PortalInvoiceReceivables;
use App\Support\DocumentFiles;
use App\Support\LeadAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PaymentProofService
{
    public function canReview(User $user): bool
    {
        return $user->is_active && in_array($user->role, ['admin', 'super_admin', 'finance'], true);
    }

    public function canRelink(User $user): bool
    {
        return $user->is_active && $user->isAdmin() && ! request()->attributes->has('user_view_actor');
    }

    public function canRead(User $user, Lead $lead): bool
    {
        return $user->is_active && ($this->canReview($user) || LeadAccess::canView($user, $lead));
    }

    public static function isInvoice(LeadDocument $document): bool
    {
        return $document->source_variant === 'invoice' || str_starts_with((string) $document->source_variant, 'invoice:');
    }

    public static function invoiceQuery(Lead $lead)
    {
        return $lead->documents()->currentInvoice()->where('status', '!=', 'Rejected')->where(fn ($query) => $query->where('source_variant', 'invoice')->orWhere('source_variant', 'like', 'invoice:%'));
    }

    public function currency(LeadDocument $invoice): string
    {
        return strtoupper(($invoice->notes['engagement_currency'] ?? null) ?: ($this->receiptReceivable($invoice)?->currency ?: 'NZD'));
    }

    public function receiptCurrency(CaseFinancePayment $payment): string
    {
        return strtoupper($payment->currency ?: (CaseFinancial::where('lead_id', $payment->lead_id)->value('currency') ?: 'NZD'));
    }

    private function cents($value): int
    {
        return (int) round((float) $value * 100);
    }

    public function invoiceSummary(LeadDocument $invoice, bool $includeVoidedLedger = false): array
    {
        $currency = $this->currency($invoice);
        $payments = $invoice->relationLoaded('invoicePayments') ? $invoice->invoicePayments : $invoice->invoicePayments()->get();
        $casePayments = $payments->filter(fn ($payment) => $this->receiptCurrency($payment) === $currency && $this->cents($payment->amount) > 0);
        $ledgerPayments = $this->ledgerReceipts($invoice, $casePayments, $currency, $includeVoidedLedger);
        $confirmed = $casePayments->concat($ledgerPayments)->sum(fn ($payment) => $this->cents($payment->amount));
        $lastPayment = $casePayments->map(fn ($payment) => $payment->paid_at?->toDateString())
            ->concat($ledgerPayments->map(fn ($payment) => $payment->paid_on?->toDateString()))->filter()->max();
        $total = $invoice->invoice_total !== null ? $this->cents($invoice->invoice_total) : null;
        $legacyPaid = $invoice->status === LeadDocument::STATUS_APPROVED && $confirmed === 0;
        $paid = $legacyPaid || ($total !== null && $total >= 0 && $confirmed >= $total);

        return ['total' => $total !== null ? (float) ($total / 100) : null, 'confirmed' => $legacyPaid ? null : (float) ($confirmed / 100),
            'remaining' => $paid ? 0.0 : ($total !== null ? (float) (max(0, $total - $confirmed) / 100) : null),
            'currency' => $currency, 'paid' => $paid, 'legacy_paid' => $legacyPaid, 'last_payment_date' => $lastPayment];
    }

    private function isLedgerReceipt(FinancePayment $payment): bool
    {
        return $this->cents($payment->amount) > 0 && ! preg_match('/\(CFP-\d+\)$/Di', trim((string) $payment->reference));
    }

    public function confirmedRefundReceipts(LeadDocument $invoice): Collection
    {
        if (! in_array($invoice->status, [LeadDocument::STATUS_STAFF_SHARED, LeadDocument::STATUS_APPROVED], true)) {
            return collect();
        }

        $currency = $this->currency($invoice);
        $casePayments = $invoice->invoicePayments->filter(fn (CaseFinancePayment $payment) =>
            $payment->lead_id === $invoice->lead_id && $this->receiptCurrency($payment) === $currency
            && $this->cents($payment->amount) > 0);
        $casePayments->loadMissing('proofReviews');
        $verified = $casePayments->filter(fn (CaseFinancePayment $payment) =>
            $payment->finance_verified || $payment->proofReviews->isNotEmpty());

        return $verified->concat($this->ledgerReceipts($invoice, $casePayments, $currency, true));
    }

    private function ledgerReceipts(LeadDocument $invoice, Collection $casePayments, string $currency, bool $includeVoided = false): Collection
    {
        $receivable = $this->receiptReceivable($invoice);
        if (! $receivable || (! $includeVoided && $receivable->status === 'void') || strtoupper($receivable->currency) !== $currency) {
            return collect();
        }

        return $receivable->payments->filter(fn (FinancePayment $ledger) =>
            $this->isLedgerReceipt($ledger) && ! $casePayments->contains(fn ($case) =>
                filled($ledger->reference) && $ledger->paid_on && $case->paid_at?->eq($ledger->paid_on)
                && $this->cents($case->amount) === $this->cents($ledger->amount)
                && strcasecmp(trim((string) $ledger->reference), trim((string) $case->reference)) === 0));
    }

    private function receiptReceivable(LeadDocument $invoice): ?FinanceReceivable
    {
        if (! $invoice->relationLoaded('proofReceivable')) {
            $this->loadProofReceivables(collect([$invoice]));
        }

        return $invoice->getRelation('proofReceivable');
    }

    private function loadProofReceivables(Collection $invoices): void
    {
        (new \Illuminate\Database\Eloquent\Collection($invoices->all()))->loadMissing('receivable.payments');
        $unlinked = $invoices->filter(fn ($invoice) => ! $invoice->receivable && filled($invoice->invoice_number) && $invoice->invoice_total !== null);
        $imports = collect();
        if ($unlinked->isNotEmpty()) {
            (new \Illuminate\Database\Eloquent\Collection($unlinked->all()))->loadMissing('lead:id,first_name,last_name');
            $references = $unlinked->flatMap(function ($invoice) {
                $ref = PortalInvoiceReceivables::reference($invoice->invoice_number);

                return [$invoice->invoice_number, 'INVOICE-'.$ref, 'INV-'.$ref, $ref];
            })->unique()->values();
            $imports = FinanceReceivable::whereNull('invoice_document_id')
                ->where('notes', 'like', '%[afirmo-source:INVOICE:%')
                ->where('notes', 'like', '%Existing Luvep invoice document:%')
                ->whereIn('invoice_no', $references)->get()
                ->groupBy(fn (FinanceReceivable $row) => preg_match('/\bExisting Luvep invoice document:\s*(\d+)\b/i', (string) $row->notes, $match) ? (int) $match[1] : 0);
        }
        $used = [];
        foreach ($invoices as $invoice) {
            $receivable = $invoice->receivable;
            if ($receivable && $receivable->lead_id !== $invoice->lead_id) {
                $receivable = null;
            } elseif (! $receivable && $unlinked->contains($invoice)) {
                $matches = $imports->get($invoice->id, collect())->filter(fn (FinanceReceivable $row) =>
                    PortalInvoiceReceivables::reference($row->invoice_no) === PortalInvoiceReceivables::reference($invoice->invoice_number)
                    && $this->cents($row->amount) === $this->cents($invoice->invoice_total)
                    && ($row->lead_id === $invoice->lead_id || ($row->lead_id === null && $invoice->lead
                        && strcasecmp(trim($row->client_name), trim($invoice->lead->first_name.' '.$invoice->lead->last_name)) === 0)));
                if ($matches->count() === 1) {
                    $receivable = $matches->first();
                }
            }
            $invoice->setRelation('proofReceivable', $receivable);
            if ($receivable && ! $receivable->relationLoaded('payments')) {
                $used[$receivable->id] = $receivable;
            }
        }
        (new \Illuminate\Database\Eloquent\Collection($used))->load('payments');
    }

    public function metadata(LeadDocument $proof): ?array
    {
        $review = $proof->proofReview;
        if (! $review) {
            return null;
        }
        $invoice = $review->invoice;
        $payment = $review->payment ?? $review->ledgerPayment;

        return ['invoice_id' => $invoice->id, 'invoice_number' => $invoice->invoice_number ?: $invoice->original_name,
            'currency' => $this->currency($invoice), 'finance_payment_id' => $review->finance_payment_id,
            'ledger_payment_id' => $review->ledger_payment_id,
            'amount' => $payment ? (float) $payment->amount : null, 'paid_at' => ($payment instanceof FinancePayment ? $payment->paid_on : $payment?->paid_at)?->toDateString(),
            'reference' => $payment?->reference, 'supporting' => $review->supporting,
            'summary' => $this->invoiceSummary($invoice)];
    }

    public function reviewOptions(LeadDocument $proof): array
    {
        $pack = $proof->notes['engagement_pack_id'] ?? null;
        $invoices = self::invoiceQuery($proof->lead)
            ->when($pack === null, fn ($query) => $query->whereNull('notes->engagement_pack_id'), fn ($query) => $query->where('notes->engagement_pack_id', $pack))
            ->whereDoesntHave('receivable', fn ($query) => $query->where('status', 'void'))
            ->with(['invoicePayments', 'receivable.payments'])->latest('id')->get();
        $this->loadProofReceivables($invoices);
        $invoices = $invoices->reject(fn ($invoice) => $this->receiptReceivable($invoice)?->status === 'void');
        $casePayments = CaseFinancePayment::where('lead_id', $proof->lead_id)->where('amount', '>', 0)->orderByDesc('paid_at')->get();
        $invoiceIds = $invoices->modelKeys();
        $caseOptions = $casePayments->filter(fn ($payment) => ! $payment->invoice_document_id || in_array($payment->invoice_document_id, $invoiceIds, true))
            ->map(fn ($payment) => [
                'id' => $payment->id, 'invoice_id' => $payment->invoice_document_id, 'amount' => (float) $payment->amount,
                'currency' => $this->receiptCurrency($payment), 'paid_at' => $payment->paid_at?->toDateString(), 'reference' => $payment->reference,
            ]);
        $ledgerOptions = $invoices->flatMap(function (LeadDocument $invoice) use ($casePayments) {
            $recordedCurrency = $invoice->notes['engagement_currency'] ?? null;
            $currency = strtoupper($recordedCurrency ?: ($this->receiptReceivable($invoice)?->currency ?? 'NZD'));
            $comparable = $casePayments->filter(fn ($payment) => (! $payment->invoice_document_id || $payment->invoice_document_id === $invoice->id)
                && $this->receiptCurrency($payment) === $currency);

            return $this->ledgerReceipts($invoice, $comparable, $currency)->map(fn (FinancePayment $payment) => [
                'id' => 'ledger:'.$payment->id, 'invoice_id' => $invoice->id, 'amount' => (float) $payment->amount,
                'currency' => $currency, 'paid_at' => $payment->paid_on?->toDateString(), 'reference' => $payment->reference,
            ])->values();
        });

        return ['invoices' => $invoices->map(fn ($invoice) => ['id' => $invoice->id,
            'number' => $invoice->invoice_number ?: $invoice->original_name, 'currency_recorded' => ! empty($invoice->notes['engagement_currency']), 'summary' => $this->invoiceSummary($invoice)])->values(),
            'payments' => $caseOptions->concat($ledgerOptions)->sortByDesc('paid_at')->values(), 'review' => $this->metadata($proof), 'status' => $proof->status,
            'note' => $proof->note, 'reviewed_by' => $proof->reviewer?->name, 'reviewed_at' => $proof->reviewed_at?->toIso8601String()];
    }

    public function relinkOptions(LeadDocument $proof, array $options): ?array
    {
        $review = $options['review'];
        if ($proof->status !== LeadDocument::STATUS_APPROVED || ! $review || $review['amount'] === null) {
            return null;
        }

        $current = $review['finance_payment_id'] ? (string) $review['finance_payment_id'] : 'ledger:'.$review['ledger_payment_id'];
        $receipts = $options['payments']->filter(fn ($payment) => (string) $payment['id'] !== $current
            && $payment['invoice_id'] === $review['invoice_id'] && $payment['currency'] === $review['currency'])->values();
        $history = ActivityLog::where('action', 'payment_proof.relinked')
            ->where('entity_type', LeadDocument::class)->where('entity_id', $proof->id)->latest('id')->get()
            ->map(fn (ActivityLog $event) => [
                'id' => $event->id, 'actor' => $event->actor_name, 'at' => $event->created_at->toIso8601String(),
                'reason' => $event->properties['reason'], 'before' => $event->changes['before'], 'after' => $event->changes['after'],
            ]);

        return ['current' => $current, 'receipts' => $receipts, 'history' => $history];
    }

    public function relink(User $user, LeadDocument $document, string $expected, string $receipt, string $reason): void
    {
        abort_unless($this->canRelink($user), 403);
        DB::transaction(function () use ($document, $expected, $receipt, $reason) {
            $lead = Lead::whereKey($document->lead_id)->lockForUpdate()->firstOrFail();
            $proof = $lead->documents()->whereKey($document->id)->where('source_variant', 'proof_of_payment')->lockForUpdate()->firstOrFail();
            $review = PaymentProofReview::where('document_id', $proof->id)->lockForUpdate()->first();
            $invoice = $review ? self::invoiceQuery($lead)->whereKey($review->invoice_document_id)->lockForUpdate()->first() : null;
            if ($proof->status !== LeadDocument::STATUS_APPROVED || ! $invoice
                || (! $review->finance_payment_id && ! $review->ledger_payment_id)) {
                throw ValidationException::withMessages(['receipt' => 'Only confirmed proof linked to a payment can be corrected.']);
            }

            $current = $review->finance_payment_id ? (string) $review->finance_payment_id : 'ledger:'.$review->ledger_payment_id;
            if ($current === $receipt) {
                return;
            }
            if ($current !== $expected) {
                throw ValidationException::withMessages(['receipt' => 'The payment link changed. Reload the proof and review the current receipt.']);
            }

            $options = $this->reviewOptions($proof);
            $previous = $options['review'];
            $replacement = $options['payments']->first(fn ($option) => (string) $option['id'] === $receipt
                && $option['invoice_id'] === $invoice->id && $option['currency'] === $previous['currency']);
            if (! $replacement) {
                throw ValidationException::withMessages(['receipt' => 'Choose a confirmed payment from this case, invoice and currency.']);
            }

            $receivable = $this->receiptReceivable($invoice);
            if ($receivable) {
                $receivable = FinanceReceivable::whereKey($receivable->id)->lockForUpdate()->first();
            }
            $ledger = str_starts_with($receipt, 'ledger:');
            $payment = $ledger
                ? $receivable?->payments()->whereKey(substr($receipt, 7))->lockForUpdate()->first()
                : $invoice->invoicePayments()->where('lead_id', $lead->id)->whereKey($receipt)->lockForUpdate()->first();
            $currency = $ledger ? strtoupper($receivable?->currency ?? '') : ($payment ? $this->receiptCurrency($payment) : null);
            if (! $payment || $receivable?->status === 'void' || $currency !== $previous['currency']
                || ($ledger ? ! $this->isLedgerReceipt($payment) : $this->cents($payment->amount) <= 0)) {
                throw ValidationException::withMessages(['receipt' => 'This receipt is no longer eligible. Reload the proof and choose another payment.']);
            }

            $review->update([
                'finance_payment_id' => $ledger ? null : $payment->id,
                'ledger_payment_id' => $ledger ? $payment->id : null,
                'supporting' => true,
            ]);
            ActivityLog::record('payment_proof.relinked', [
                'description' => 'Corrected confirmed payment proof link',
                'entity_type' => LeadDocument::class, 'entity_id' => $proof->id,
                'properties' => ['lead_id' => $lead->id, 'invoice_id' => $invoice->id, 'reason' => $reason],
                'changes' => [
                    'before' => ['id' => $current, 'amount' => $previous['amount'], 'currency' => $previous['currency'],
                        'paid_at' => $previous['paid_at'], 'reference' => $previous['reference'], 'supporting' => $previous['supporting']],
                    'after' => ['id' => $receipt, 'amount' => (float) $payment->amount, 'currency' => $currency,
                        'paid_at' => ($ledger ? $payment->paid_on : $payment->paid_at)?->toDateString(), 'reference' => $payment->reference, 'supporting' => true],
                ],
            ]);
        }, 3);
    }

    public static function assertReferenceAvailable(int $leadId, string $reference): void
    {
        if (trim($reference) !== '' && CaseFinancePayment::where('lead_id', $leadId)->whereRaw('LOWER(TRIM(reference)) = ?', [mb_strtolower(trim($reference))])->exists()) {
            throw ValidationException::withMessages(['reference' => 'This transfer reference is already recorded. Link the proof to the existing payment instead.']);
        }
    }

    public static function assertEvidenceCanBeDeleted(LeadDocument $document): void
    {
        if (self::isInvoice($document) && ($document->receivable()->exists() || ! empty($document->notes['invoice_replaced_by']))) {
            throw ValidationException::withMessages(['document' => 'This issued invoice is linked to Finance. Ask Finance to void it if it was issued in error.']);
        }
        if ($document->source_variant === 'proof_of_payment'
            || PaymentProofReview::where('invoice_document_id', $document->id)->exists()
            || $document->invoicePayments()->exists()) {
            throw ValidationException::withMessages(['document' => 'Payment evidence and invoices with recorded payments are retained for reconciliation. Ask Finance to review a correction.']);
        }
    }

    public function canDeleteProof(User $user, LeadDocument $proof): bool
    {
        return $this->canReview($user) && $proof->source_variant === 'proof_of_payment'
            && in_array($proof->status, [LeadDocument::STATUS_SUBMITTED, LeadDocument::STATUS_UNDER_REVIEW, LeadDocument::STATUS_REJECTED], true)
            && ! $proof->proofReview?->finance_payment_id && ! $proof->proofReview?->ledger_payment_id;
    }

    public function deleteProof(User $user, LeadDocument $document): void
    {
        abort_unless($this->canReview($user), 403);
        DB::transaction(function () use ($user, $document) {
            $lead = Lead::whereKey($document->lead_id)->lockForUpdate()->firstOrFail();
            $proof = $lead->documents()->whereKey($document->id)->where('source_variant', 'proof_of_payment')->lockForUpdate()->firstOrFail();
            if (! $this->canDeleteProof($user, $proof)) {
                throw ValidationException::withMessages(['document' => 'This proof is retained for reconciliation. Ask Finance to review any correction.']);
            }
            $proof->proofReview?->delete();
            $proof->delete();
            $lead->recordStaffActivity('Deleted payment proof '.$proof->original_name);
            ActivityLog::record('payment_proof.deleted', ['description' => 'Deleted unconfirmed payment proof', 'properties' => [
                'subject_type' => 'Lead', 'subject_id' => $lead->id, 'document_id' => $proof->id,
            ]]);
            DB::afterCommit(function () use ($proof) {
                if (! LeadDocument::where('file_path', $proof->file_path)->exists()) {
                    try {
                        DocumentFiles::delete($proof->file_path);
                    } catch (\Throwable $exception) {
                        report($exception);
                    }
                }
            });
        });
    }

    public function casePaymentSummary(): Collection
    {
        $invoices = LeadDocument::query()
            ->currentInvoice()
            ->where(fn ($query) => $query->where('source_variant', 'invoice')->orWhere('source_variant', 'like', 'invoice:%'))
            ->whereIn('status', [LeadDocument::STATUS_STAFF_SHARED, LeadDocument::STATUS_APPROVED])
            ->whereHas('lead', fn ($query) => $query->immigrationCase())
            ->with(['lead:id,first_name,last_name,lead_id', 'invoicePayments', 'receivable.payments', 'paymentRefunds'])->get();
        $this->loadProofReceivables($invoices);
        $invoices = $invoices->reject(fn ($invoice) => $this->receiptReceivable($invoice)?->status === 'void'
            && $invoice->paymentRefunds->isEmpty() && $this->confirmedRefundReceipts($invoice)->isEmpty());

        return $invoices->groupBy(fn ($invoice) => $invoice->lead_id.':'.$this->currency($invoice))->map(function (Collection $documents) {
            $summaries = $documents->map(function ($invoice) {
                $void = $this->receiptReceivable($invoice)?->status === 'void';
                $summary = $this->invoiceSummary($invoice, $void);
                if ($void) {
                    $summary['remaining'] = 0;
                    $summary['paid'] = true;
                }

                return $summary;
            });
            $refunds = $documents->flatMap->paymentRefunds;
            $refunded = $refunds->where('status', 'completed')->sum('amount_cents') / 100;
            $latest = $documents->first();
            $hasUnverifiedPayment = $summaries->contains('legacy_paid', true);
            if (! $hasUnverifiedPayment && ! $summaries->contains(fn ($summary) => $summary['confirmed'] > 0)) {
                return null;
            }

            $status = $summaries->every(fn ($summary) => $summary['paid']) ? 'paid' : 'partially_paid';

            $gross = $summaries->containsStrict('confirmed', null) ? null : round($summaries->sum('confirmed'), 2);
            $refundStatus = match (true) {
                $refunds->contains('status', 'pending') => 'refund_pending',
                $refunds->contains('status', 'requested') => 'refund_awaiting_approval',
                $refunded > 0 && $gross !== null && $refunded >= $gross => 'refunded',
                $refunded > 0 => 'partially_refunded',
                default => null,
            };

            return [
                'case_id' => $latest->lead_id, 'case_ref' => $latest->lead?->lead_id,
                'case_name' => trim($latest->lead?->first_name.' '.$latest->lead?->last_name),
                'currency' => $this->currency($latest),
                'total_due' => $summaries->containsStrict('total', null) ? null : round($summaries->sum('total'), 2),
                'amount_paid' => $gross,
                'amount_refunded' => $refunds->isEmpty() ? null : (float) $refunded,
                'net_retained' => $gross === null ? null : round($gross - $refunded, 2),
                'has_refunds' => $refunds->isNotEmpty(),
                'payment_date' => $summaries->pluck('last_payment_date')->filter()->max(),
                'balance' => $hasUnverifiedPayment || $summaries->containsStrict('remaining', null)
                    ? null : round($summaries->sum('remaining'), 2),
                'status' => $refundStatus ?? ($hasUnverifiedPayment ? 'payment_unverified' : $status),
            ];
        })->filter()->sortByDesc('payment_date')->values();
    }

    public function review(User $user, LeadDocument $document, array $input): bool
    {
        abort_unless($this->canReview($user), 403);
        $data = Validator::make($input, ['status' => ['required', Rule::in(['Submitted', 'UnderReview', 'Approved', 'Rejected'])],
            'note' => ['nullable', 'string', 'max:500']])->validate();

        return DB::transaction(function () use ($user, $document, $input, $data) {
            $lead = Lead::whereKey($document->lead_id)->lockForUpdate()->firstOrFail();
            $proof = LeadDocument::where('lead_id', $lead->id)->whereKey($document->id)->lockForUpdate()->firstOrFail();
            abort_unless($proof->source_variant === 'proof_of_payment', 404);
            if ($proof->status === 'Approved') {
                if ($data['status'] === 'Approved') {
                    return false;
                }
                throw ValidationException::withMessages(['status' => 'Confirmed payment evidence cannot be changed through this action. Ask Finance to review a correction.']);
            }
            if ($proof->status === $data['status'] && ($data['note'] ?? $proof->note) === $proof->note) {
                return false;
            }

            $invoice = $payment = $ledgerPayment = null;
            $newlySettled = false;
            if ($data['status'] === 'Approved') {
                $paymentData = Validator::make($input, [
                    'invoice_id' => ['required', 'integer'], 'payment_mode' => ['required', Rule::in(['new', 'existing'])],
                    'amount' => ['required_if:payment_mode,new', 'nullable', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999999.99'],
                    'paid_at' => ['required_if:payment_mode,new', 'nullable', 'date', 'before_or_equal:today'],
                    'reference' => ['required_if:payment_mode,new', 'nullable', 'string', 'max:120'],
                    'finance_payment_id' => ['nullable', 'integer', 'prohibits:ledger_payment_id'],
                    'ledger_payment_id' => ['nullable', 'integer'],
                ])->validate();
                $invoice = self::invoiceQuery($lead)->whereKey($paymentData['invoice_id'])->lockForUpdate()->first();
                $pack = $proof->notes['engagement_pack_id'] ?? null;
                if (! $invoice || ($invoice->notes['engagement_pack_id'] ?? null) !== $pack) {
                    throw ValidationException::withMessages(['invoice_id' => 'Choose an invoice from this client and engagement pack.']);
                }
                $receivable = $this->receiptReceivable($invoice);
                if ($receivable?->status === 'void') {
                    throw ValidationException::withMessages(['invoice_id' => 'Choose an active invoice.']);
                }
                $review = PaymentProofReview::where('document_id', $proof->id)->first();
                if ($review && $review->invoice_document_id !== $invoice->id) {
                    throw ValidationException::withMessages(['invoice_id' => 'This proof was uploaded for a different invoice.']);
                }
                if ($invoice->invoice_total === null || (float) $invoice->invoice_total <= 0) {
                    throw ValidationException::withMessages(['invoice_id' => 'Record a positive invoice total before verifying a payment.']);
                }
                if (empty($invoice->notes['engagement_currency'])) {
                    $legacyCurrency = Validator::make($input, ['invoice_currency' => ['required', Rule::in(['NZD', 'USD'])]])->validate()['invoice_currency'];
                    if ($receivable && strtoupper($receivable->currency) !== $legacyCurrency) {
                        throw ValidationException::withMessages(['invoice_currency' => 'The selected currency does not match the linked Finance invoice.']);
                    }
                    $invoice->update(['notes' => array_merge($invoice->notes ?? [], ['engagement_currency' => $legacyCurrency])]);
                }
                if (! empty($input['invoice_currency']) && $input['invoice_currency'] !== $this->currency($invoice)) {
                    throw ValidationException::withMessages(['invoice_currency' => 'The invoice currency was updated. Reopen the proof and check the invoice before confirming.']);
                }
                $wasPaid = $this->invoiceSummary($invoice)['paid'];
                $currency = $this->currency($invoice);
                if ($paymentData['payment_mode'] === 'existing' && filled($paymentData['ledger_payment_id'] ?? null)) {
                    $receivable = $receivable ? FinanceReceivable::whereKey($receivable->id)->where('status', '!=', 'void')
                        ->where('currency', $currency)->lockForUpdate()->first() : null;
                    $ledgerPayment = $receivable?->payments()->whereKey($paymentData['ledger_payment_id'])->lockForUpdate()->first();
                    if (! $ledgerPayment || ! $this->isLedgerReceipt($ledgerPayment)) {
                        throw ValidationException::withMessages(['finance_payment_id' => 'Choose a payment for this client, invoice and currency.']);
                    }
                } elseif ($paymentData['payment_mode'] === 'existing') {
                    $payment = CaseFinancePayment::where('lead_id', $lead->id)->whereKey($paymentData['finance_payment_id'] ?? 0)->lockForUpdate()->first();
                    if (! $payment || $this->cents($payment->amount) <= 0 || ($payment->invoice_document_id !== null && $payment->invoice_document_id !== $invoice->id) || $this->receiptCurrency($payment) !== $currency) {
                        throw ValidationException::withMessages(['finance_payment_id' => 'Choose a payment for this client, invoice and currency.']);
                    }
                    if ($payment->invoice_document_id === null) {
                        $payment->update(['invoice_document_id' => $invoice->id, 'currency' => $currency]);
                    }
                } else {
                    $reference = trim($paymentData['reference']);
                    if ($reference === '') {
                        throw ValidationException::withMessages(['reference' => 'Enter the transfer reference.']);
                    }
                    self::assertReferenceAvailable($lead->id, $reference);
                    if ($receivable?->payments()->whereRaw('LOWER(TRIM(reference)) = ?', [mb_strtolower($reference)])->exists()) {
                        throw ValidationException::withMessages(['reference' => 'This transfer reference is already recorded. Link the proof to the existing payment instead.']);
                    }
                    $payment = CaseFinancePayment::create(['lead_id' => $lead->id, 'invoice_document_id' => $invoice->id,
                        'currency' => $currency, 'amount' => $paymentData['amount'], 'paid_at' => $paymentData['paid_at'],
                        'reference' => $reference, 'method' => 'bank_transfer', 'recorded_by' => $user->id]);
                }
                PaymentProofReview::updateOrCreate(['document_id' => $proof->id], [
                    'invoice_document_id' => $invoice->id, 'finance_payment_id' => $payment?->id,
                    'ledger_payment_id' => $ledgerPayment?->id, 'supporting' => $paymentData['payment_mode'] === 'existing']);
                $invoice->unsetRelation('invoicePayments');
                $invoice->unsetRelation('receivable');
                $invoice->unsetRelation('proofReceivable');
                $summary = $this->invoiceSummary($invoice);
                $newlySettled = ! $wasPaid && $summary['paid'];
                if ($newlySettled) {
                    $invoice->update(['status' => 'Approved', 'reviewed_by' => $user->id, 'reviewed_at' => now()]);
                }
            } elseif ($data['status'] === 'Rejected') {
                Validator::make($input, ['note' => ['required', 'string', 'max:500']])->validate();
            }

            $proof->update(['status' => $data['status'], 'note' => $data['status'] === 'Approved' ? null : ($data['note'] ?? $proof->note),
                'reviewed_by' => $user->id, 'reviewed_at' => now()]);
            $lead->recordStaffActivity($data['status'].' payment proof '.$proof->original_name);
            ActivityLog::record('payment_proof.reviewed', ['description' => 'Payment proof '.$data['status'], 'properties' => [
                'subject_type' => 'Lead', 'subject_id' => $lead->id, 'document_id' => $proof->id,
                'status' => $data['status'], 'note' => $proof->note, 'invoice_id' => $invoice?->id,
                'finance_payment_id' => $payment?->id, 'ledger_payment_id' => $ledgerPayment?->id,
                'amount' => ($payment ?? $ledgerPayment)?->amount,
                'currency' => $payment ? $this->receiptCurrency($payment) : ($ledgerPayment ? $this->currency($invoice) : null),
            ]]);

            if ($newlySettled) {
                // A separate invoice can remain outstanding on the same case.
                $outstanding = self::invoiceQuery($lead)->with(['invoicePayments', 'receivable.payments'])->get()->contains(fn ($item) => ! $this->invoiceSummary($item)['paid']);
                $advanced = false;
                if (! $outstanding) {
                    $advanced = Lead::withoutEvents(fn () => $lead->advanceImmigrationStage('Invoice Paid',
                        ['For Assessment', 'Endorsed', 'Agreement Sent', 'Agreement Signed', 'For Agreement & Invoice', 'Request for Information'], $user->id));
                }
                DB::afterCommit(function () use ($lead, $invoice, $advanced) {
                    try {
                        $sent = app(EmailAutomationService::class)->fire('immigration.invoice.paid', $lead, [
                            'invoice_number' => $invoice->invoice_number ?? '', 'invoice_total' => $invoice->invoice_total,
                            'currency' => $this->currency($invoice),
                        ]);
                        if (! $sent && $advanced) {
                            SendLeadFollowupEmail::sendKey('invoice_paid', $lead);
                        }
                    } catch (\Throwable $exception) {
                        Log::warning('Payment settlement notification failed', ['lead_id' => $lead->id, 'invoice_id' => $invoice->id, 'error' => $exception->getMessage()]);
                    }
                });
            }

            return true;
        });
    }
}
