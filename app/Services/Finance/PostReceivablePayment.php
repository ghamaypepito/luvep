<?php

namespace App\Services\Finance;

use App\Models\ActivityLog;
use App\Models\FinanceReceivable;
use App\Services\PaymentProofService;
use Illuminate\Validation\ValidationException;

class PostReceivablePayment
{
    /** Call inside the invoice transaction after validating the receipt. */
    public function post(FinanceReceivable $receivable, array $data): void
    {
        if ($receivable->isStudentVisaInvoice()) {
            $this->recordStudentVisaReceipt($receivable, $data);
        } else {
            $receivable->payments()->create($data + ['recorded_by' => auth()->id()]);
        }

        // A payment implies the invoice was issued; settle it when fully paid.
        $receivable->refresh();
        if ($receivable->status !== 'void' && $receivable->balance <= 0.005) {
            $receivable->update(['status' => 'paid']);
        } elseif ($receivable->status === 'draft') {
            $receivable->update(['status' => 'sent']);
        }
    }

    private function recordStudentVisaReceipt(FinanceReceivable $receivable, array $data): void
    {
        if ($receivable->status === 'void') {
            throw ValidationException::withMessages(['amount' => 'Record payments against an active invoice.']);
        }

        PaymentProofService::assertReferenceAvailable($receivable->lead_id, $data['reference']);
        $receipt = $receivable->invoicePayments()->create([
            'lead_id' => $receivable->lead_id,
            'currency' => $receivable->currency,
            'amount' => $data['amount'],
            'paid_at' => $data['paid_on'],
            'method' => $data['method'] ?? null,
            'reference' => trim($data['reference']),
            'recorded_by' => auth()->id(),
            'finance_verified' => true,
        ]);
        $mirror = $receivable->payments()->where('reference', 'like', '%(CFP-'.$receipt->id.')')->first();
        if (! $mirror) {
            throw ValidationException::withMessages(['amount' => 'Finance could not link this receipt to the invoice ledger. No payment was recorded.']);
        }
        $mirror->update(['notes' => $data['notes'] ?? null]);

        ActivityLog::record('finance.invoice_payment_recorded', [
            'portal' => 'finance', 'entity_type' => FinanceReceivable::class, 'entity_id' => $receivable->id,
            'description' => 'Recorded a verified Student Visa invoice receipt',
            'properties' => ['invoice_document_id' => $receivable->invoice_document_id, 'case_finance_payment_id' => $receipt->id],
        ]);
    }
}
