<?php

namespace App\Services\Immigration;

use App\Models\CaseFinancial;
use App\Models\FinanceReceivable;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\PaymentProofReview;
use App\Services\Finance\PortalInvoiceReceivables;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class EngagementInvoiceRevision
{
    public function source(Lead $lead, int $id, bool $lock = false): LeadDocument
    {
        $invoice = EngagementArchive::activeDocuments($lead->documents()->getQuery())
            ->whereKey($id)->where('source_variant', 'invoice')
            ->where('source', LeadDocument::SOURCE_GENERATED)
            ->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        $notes = $invoice->notes ?? [];
        if (empty($notes['engagement_sent_at']) || empty($notes['engagement_pack_id'])
            || ! $invoice->invoice_number || ! $invoice->invoice_total
            || $invoice->status === LeadDocument::STATUS_REJECTED
            || ! empty($notes['invoice_replaced_by']) || ! empty($notes['invoice_voided_from_immigration_at'])) {
            $this->fail('Choose the current sent invoice from an engagement.');
        }

        return $invoice;
    }

    public function draft(LeadDocument $invoice): ?LeadDocument
    {
        return LeadDocument::where('lead_id', $invoice->lead_id)
            ->where('notes->invoice_revision_of', $invoice->id)->whereNull('notes->engagement_sent_at')
            ->where('source_variant', 'invoice')->latest('id')->first();
    }

    public function ledger(LeadDocument $invoice, bool $lock = false): FinanceReceivable
    {
        $receivable = $invoice->receivable()->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if (! $receivable || $receivable->lead_id !== $invoice->lead_id
            || $receivable->invoice_no !== $invoice->invoice_number
            || (float) $receivable->amount !== (float) $invoice->invoice_total
            || ! in_array($receivable->status, ['sent', 'issued'], true)
            || $receivable->internal_settlement_pending || $receivable->payments()->exists()
            || $invoice->status === LeadDocument::STATUS_APPROVED || $invoice->invoicePayments()->exists()
            || $invoice->paymentRefunds()->exists()
            || PaymentProofReview::where('invoice_document_id', $invoice->id)->exists()) {
            $this->fail('Finance must review this invoice before it can be revised because its receivable or payment records need reconciliation.');
        }

        return $receivable;
    }

    public function issue(LeadDocument $original, LeadDocument $revision, FinanceReceivable $receivable, string $originalPdf): void
    {
        $notes = $revision->notes;
        $notes['engagement_pack_id'] = $original->notes['engagement_pack_id'];
        $notes['engagement_sent_at'] = now()->toIso8601String();
        $notes['invoice_finance']['draft'] = false;
        $revision->update(['notes' => $notes, 'status' => LeadDocument::STATUS_STAFF_SHARED]);
        $original->update(['notes' => $original->notes + ['invoice_replaced_by' => $revision->id]]);

        $previousReference = PortalInvoiceReceivables::reference($original->invoice_number);
        $receivable->invoiceReplacements()->create([
            'issued_by' => auth()->id(),
            'previous_number' => $original->invoice_number,
            'previous_reference' => $previousReference,
            'previous_path' => $original->file_path,
            'previous_filename' => $original->original_name,
            'previous_hash' => hash('sha256', $originalPdf),
            'replacement_number' => $revision->invoice_number,
            'replacement_reference' => PortalInvoiceReceivables::reference($revision->invoice_number),
            'reason' => 'Engagement invoice revised and emailed to the client',
        ]);
        $receivable->update([
            'invoice_document_id' => $revision->id,
            'invoice_no' => $revision->invoice_number,
            'amount' => $revision->invoice_total,
            'issue_date' => $notes['invoice_finance']['issue_date'],
            'due_date' => $notes['invoice_finance']['due_date'],
        ]);
        $financial = CaseFinancial::where('lead_id', $revision->lead_id)->lockForUpdate()->first();
        if ($financial?->invoice_no && PortalInvoiceReceivables::reference($financial->invoice_no) === $previousReference) {
            $financial->forceFill(['invoice_no' => $revision->invoice_number, 'updated_by' => auth()->id()])->saveQuietly();
        }
    }

    public function originalPdf(LeadDocument $invoice): string
    {
        $bytes = Storage::disk('local')->get($invoice->file_path);
        if (! $bytes) {
            $this->fail('The sent invoice PDF is unavailable.');
        }

        return $bytes;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['invoice' => $message]);
    }
}
