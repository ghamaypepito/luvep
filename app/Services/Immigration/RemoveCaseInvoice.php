<?php

namespace App\Services\Immigration;

use App\Models\ActivityLog;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\PaymentProofReview;
use App\Models\User;
use App\Services\Finance\PortalInvoiceReceivables;
use App\Services\PaymentProofService;
use App\Support\DocumentFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RemoveCaseInvoice
{
    public function remove(User $actor, int $leadId, int $invoiceId, string $expectedNumber): string
    {
        return DB::transaction(function () use ($actor, $leadId, $invoiceId, $expectedNumber) {
            $lead = Lead::immigrationCase()->whereKey($leadId)->lockForUpdate()->firstOrFail();
            $invoice = $lead->documents()->whereKey($invoiceId)->where('source_variant', 'invoice')
                ->where('source', LeadDocument::SOURCE_GENERATED)->lockForUpdate()->firstOrFail();
            if ($invoice->invoice_number !== $expectedNumber) {
                $this->blocked('The invoice changed. Refresh the list and review it again.');
            }
            if (! empty($invoice->notes['invoice_voided_from_immigration_at'])) {
                return 'Invoice was already removed and its Finance entry is void.';
            }
            $receivable = $invoice->receivable()->lockForUpdate()->first();
            if (! $receivable && app(PortalInvoiceReceivables::class)->isDraft($invoice)) {
                PaymentProofService::assertEvidenceCanBeDeleted($invoice);
                $invoice->delete();
                DB::afterCommit(fn () => DocumentFiles::delete($invoice->file_path));

                return 'Invoice draft deleted.';
            }

            abort_unless(app(PaymentProofService::class)->canReview($actor), 403);
            if (! $receivable || $receivable->lead_id !== $lead->id || $receivable->invoice_no !== $expectedNumber) {
                $this->blocked("Finance must reconcile {$expectedNumber} before it can be removed.");
            }
            if (! empty($invoice->notes['invoice_replaced_by']) || $invoice->status === LeadDocument::STATUS_APPROVED
                || ! in_array($receivable->status, ['sent', 'issued', 'void'], true) || $receivable->internal_settlement_pending
                || $receivable->payments()->exists() || $receivable->invoiceReplacements()->exists()
                || $invoice->invoicePayments()->exists() || $invoice->paymentRefunds()->exists()
                || PaymentProofReview::where('invoice_document_id', $invoice->id)->exists()) {
                $this->blocked("Finance must review {$expectedNumber} because it has payment evidence or invoice history.");
            }

            $receivable->update(['status' => 'void']);
            $invoice->update(['notes' => array_replace($invoice->notes ?? [], [
                'invoice_voided_from_immigration_at' => now()->toIso8601String(),
                'invoice_voided_from_immigration_by' => $actor->id,
            ])]);
            ActivityLog::record('finance.portal_invoice_voided_from_immigration', [
                'portal' => 'finance', 'entity_type' => $receivable::class, 'entity_id' => $receivable->id,
                'description' => "Removed {$expectedNumber} from Immigration and voided its linked receivable.",
                'properties' => ['lead_id' => $lead->id, 'invoice_document_id' => $invoice->id, 'invoice_number' => $expectedNumber],
            ]);

            return "Invoice {$expectedNumber} removed and its Finance entry voided.";
        });
    }

    private function blocked(string $message): never
    {
        throw ValidationException::withMessages(['invoice' => $message]);
    }
}
