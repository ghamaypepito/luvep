<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\CaseFinancePayment;
use App\Models\FinanceReceivable;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Services\Finance\FinanceSyncService;
use App\Services\Finance\PortalInvoiceReceivables;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;

class UnifiedCrmPayments
{
    public function __construct(private PaymentProofService $proofs) {}

    private function cents($amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private function services(string $text): array
    {
        $names = array_filter(['Education', 'Immigration', 'English', 'Accommodation'],
            fn ($name) => preg_match('/\\b'.$name.'\\b/i', $text));

        return array_values($names) ?: ['Shared'];
    }

    public function forLead(Lead $lead): array
    {
        $ledger = FinanceReceivable::where('lead_id', $lead->id)->with('payments')->get();
        $docs = PaymentProofService::invoiceQuery($lead)->with(['invoicePayments' => fn ($q) => $q->where('lead_id', $lead->id)])->get()->keyBy('id');
        $byNumber = $docs->groupBy(fn ($doc) => PortalInvoiceReceivables::reference((string) $doc->invoice_number));
        $invoices = $history = $matched = $mirrors = $byDocument = [];
        foreach ($ledger as $ar) {
            $doc = $docs->get($ar->invoice_document_id);
            $currency = strtoupper($ar->currency);
            $amount = $this->cents($ar->amount);
            // Older Finance rows may predate the invoice_document_id link.
            if (! $ar->invoice_document_id && filled($ar->invoice_no)) {
                $candidates = $byNumber->get(PortalInvoiceReceivables::reference($ar->invoice_no), collect())
                    ->filter(fn ($d) => $d->invoice_total !== null && $this->cents($d->invoice_total) === $amount
                        && $this->proofs->currency($d) === $currency && ! $ledger->contains('invoice_document_id', $d->id));
                if ($candidates->count() === 1) {
                    $doc = $candidates->first();
                }
            }
            $id = 'finance-'.$ar->id;
            if ($doc) {
                $byDocument[$doc->id] = $id;
            }
            $mock = str_starts_with($ar->invoice_no, 'MOCK-') && str_starts_with((string) $ar->description, '[Mock]');
            $services = $this->services((string) $ar->description);
            if ($services === ['Shared'] && ($doc || str_contains((string) $ar->notes, FinanceSyncService::AR_MARKER))) {
                $services = ['Immigration'];
            }
            $status = $ar->status === 'draft' ? 'draft' : $ar->payment_status;
            if ($status !== 'void' && $status !== 'draft' && (
                ($ar->status === 'paid' && $status !== 'paid')
                || ($doc && ($this->proofs->currency($doc) !== $currency
                    || ($doc->invoice_total !== null && $this->cents($doc->invoice_total) !== $amount)
                    || ($doc->status === LeadDocument::STATUS_APPROVED && $status !== 'paid')))
            )) {
                $status = 'review';
            }
            $invoices[$id] = $this->invoice($lead, $doc, $id, $ar->invoice_no, $ar->description ?: 'Invoice',
                $services, $currency, $amount, $this->cents($ar->amount_paid), $status, $ar->issue_date->toDateString(),
                $ar->due_date?->toDateString(), $mock);
            foreach ($ar->payments as $payment) {
                $reference = trim((string) $payment->reference);
                if (preg_match('/\\(CFP-(\\d+)\\)$/', $reference, $match)) {
                    $mirrors[$match[1]] = true;
                    $reference = trim(substr($reference, 0, -strlen($match[0])));
                }
                $date = $payment->paid_on->toDateString();
                $paid = $this->cents($payment->amount);
                if ($doc && $reference !== '') {
                    $matched[$doc->id][$currency][$date][$paid][mb_strtolower($reference)] = true;
                }
                $history[] = ['id' => 'payment-'.$payment->id, 'invoice' => $id, 'date' => $date, 'amount' => $paid,
                    'currency' => $currency, 'method' => $payment->method, 'reference' => $reference, 'services' => $services];
            }
        }

        foreach ($docs as $doc) {
            if (isset($byDocument[$doc->id])) {
                continue;
            }
            $id = 'document-'.$doc->id;
            $byDocument[$doc->id] = $id;
            $summary = $this->proofs->invoiceSummary($doc);
            $dates = $doc->notes['invoice_finance'] ?? [];
            $status = match (true) {
                app(PortalInvoiceReceivables::class)->isDraft($doc) => 'draft',
                $summary['paid'] => 'paid',
                $summary['total'] === null => 'review',
                ! empty($dates['due_date']) && $dates['due_date'] < today()->toDateString() => 'overdue',
                $summary['confirmed'] > 0 => 'partial',
                default => 'open',
            };
            $invoices[$id] = $this->invoice($lead, $doc, $id, $doc->invoice_number ?: $doc->original_name,
                'Case invoice', ['Immigration'], $summary['currency'],
                $summary['total'] === null ? null : $this->cents($summary['total']),
                $summary['legacy_paid'] ? null : $this->cents($summary['confirmed']), $status,
                $dates['issue_date'] ?? null, $dates['due_date'] ?? null);
        }

        foreach (CaseFinancePayment::where('lead_id', $lead->id)->get() as $payment) {
            $currency = strtoupper($this->proofs->receiptCurrency($payment));
            $date = $payment->paid_at->toDateString();
            $paid = $this->cents($payment->amount);
            $reference = trim((string) $payment->reference);
            $docId = $payment->invoice_document_id;
            if (isset($mirrors[$payment->id]) || isset($matched[$docId][$currency][$date][$paid][mb_strtolower($reference)])) {
                continue;
            }
            $invoice = $byDocument[$docId] ?? null;
            // An unmirrored receipt must not silently reduce a Finance balance.
            if ($invoice && str_starts_with($invoice, 'finance-') && !in_array($invoices[$invoice]['status'], ['void', 'draft'], true)) {
                $invoices[$invoice]['status'] = 'review';
            }
            $services = $invoices[$invoice]['services'] ?? ['Immigration'];
            $history[] = ['id' => 'case-'.$payment->id, 'invoice' => $invoice, 'date' => $date, 'amount' => $paid,
                'currency' => $currency, 'method' => $payment->method, 'reference' => $reference, 'services' => $services];
        }
        foreach (Booking::where('lead_id', $lead->id)->where('payment_status', Booking::PAYMENT_PAID)->whereNotNull('amount')->get() as $booking) {
            $history[] = ['id' => 'booking-'.$booking->id, 'invoice' => null, 'date' => $booking->paid_at?->toDateString(),
                'amount' => $this->cents($booking->amount), 'currency' => strtoupper((string) $booking->currency),
                'method' => 'Booking', 'reference' => $booking->service_type, 'services' => $this->services($booking->service_type)];
        }

        return ['today' => today()->toDateString(), 'invoices' => collect($invoices)->sortByDesc('issued')->values()->all(),
            'history' => collect($history)->sortByDesc('date')->values()->all()];
    }

    private function invoice(Lead $lead, ?LeadDocument $doc, $id, $number, $name, $services, $currency, $amount, $paid, $status, $issued, $due, $mock = false): array
    {
        $original = $doc && $doc->mime === 'application/pdf' && $doc->file_path && Storage::disk('local')->exists($doc->file_path);
        $previewUrl = route('unified-crm.invoice-preview', ['lead' => $lead, 'record' => $id], false);
        $outstanding = match ($status) {
            'draft', 'void', 'review' => null,
            'paid' => 0,
            default => max(0, $amount - $paid),
        };

        return compact('id', 'number', 'name', 'services', 'currency', 'amount', 'paid', 'outstanding',
            'status', 'issued', 'due', 'mock', 'previewUrl', 'original') + ['documentId' => $doc?->id];
    }

    public function record(Lead $lead, string $record, array $data): array
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($lead, $record, $data) {
            $lead = Lead::lockForUpdate()->findOrFail($lead->id);
            $ar = FinanceReceivable::where('lead_id', $lead->id)->lockForUpdate()->findOrFail(substr($record, 8));
            $before = $this->forLead($lead);
            $invoice = collect($before['invoices'])->firstWhere('id', $record);
            abort_unless($invoice && $invoice['outstanding'] > 0 && $invoice['outstanding'] === (int) $data['expected']
                && $invoice['currency'] === $data['currency'] && $invoice['number'] === $data['number'],
                409, 'Invoice changed or unavailable. Refresh payments and try again.');
            abort_if($this->cents($data['amount']) > $invoice['outstanding'], 422, 'Amount exceeds the outstanding balance.');
            PaymentProofService::assertReferenceAvailable($lead->id, $data['reference']);
            foreach ($before['history'] as $entry) {
                abort_if($entry['invoice'] === $record && mb_strtolower($entry['reference']) === mb_strtolower($data['reference']),
                    422, 'This payment reference is already recorded on this invoice.');
            }
            app(Finance\PostReceivablePayment::class)->post($ar, \Illuminate\Support\Arr::only($data, ['amount', 'paid_on', 'method', 'reference']));
            $after = $this->forLead($lead);
            $receipt = collect($after['history'])->where('invoice', $record)->firstWhere('reference', $data['reference']);
            $updated = collect($after['invoices'])->firstWhere('id', $record);
            abort_unless($receipt && $receipt['amount'] === $this->cents($data['amount'])
                && $updated['outstanding'] === $invoice['outstanding'] - $receipt['amount'],
                409, 'Could not reconcile the receipt. No payment was saved.');
            $after['activity'] = app(UnifiedCrmLeadActivity::class)->paymentRecorded($lead, $invoice, $receipt);
            return $after;
        });
    }

    public function preview(Lead $lead, string $record)
    {
        $data = $this->forLead($lead);
        $invoice = collect($data['invoices'])->firstWhere('id', $record);
        abort_unless($invoice, 404);
        $headers = ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store',
            'Content-Disposition' => 'inline; filename="invoice.pdf"', 'X-Content-Type-Options' => 'nosniff'];
        if ($invoice['original']) {
            $doc = PaymentProofService::invoiceQuery($lead)->findOrFail($invoice['documentId']);
            return response()->file(Storage::disk('local')->path($doc->file_path), $headers);
        }
        $history = collect($data['history'])->where('invoice', $record);
        return response(Pdf::loadView('unified-crm-invoice', compact('invoice', 'lead', 'history'))->output(), 200, $headers);
    }
}
