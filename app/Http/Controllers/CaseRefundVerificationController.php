<?php

namespace App\Http\Controllers;

use App\Models\CasePaymentRefund;
use App\Models\LeadDocument;
use App\Services\CaseRefundService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;

class CaseRefundVerificationController extends Controller
{
    private function cases(): Builder
    {
        return CasePaymentRefund::query()->whereHas('invoice.lead', fn (Builder $lead) => $lead->immigrationCase());
    }

    public function index(Request $request, CaseRefundService $refunds)
    {
        abort_unless($refunds->canApprove($request->user()), 403);
        $selection = $request->validate(['refund' => ['nullable', 'integer', 'min:1']])['refund'] ?? null;

        $requests = $this->cases()->with(['invoice.lead:id,first_name,last_name,lead_id', 'requester:id,name', 'approver:id,name', 'decliner:id,name'])
            ->when($selection, fn (Builder $query) => $query->whereKey($selection),
                fn (Builder $query) => $query->where('status', CasePaymentRefund::REQUESTED))
            ->oldest('id')->paginate(25)->withQueryString()->through(function (CasePaymentRefund $refund) {
                /** @var LeadDocument $invoice */
                $invoice = $refund->invoice;
                $lead = $invoice->lead;

                return [
                    'id' => $refund->id, 'status' => $refund->status, 'case_name' => trim($lead->first_name.' '.$lead->last_name),
                    'case_reference' => $lead->lead_id ?: 'Case #'.$lead->id, 'case_url' => "/portal/immigration/cases/{$lead->id}/profile",
                    'invoice_reference' => $invoice->invoice_number ?: 'Invoice #'.$invoice->id,
                    'amount' => $refund->amount_cents / 100, 'currency' => $refund->currency, 'reason' => $refund->reason,
                    'requested_by' => $refund->requester?->name, 'requested_on' => $refund->created_at->toDateString(),
                    'approved_by' => $refund->approver?->name, 'declined_by' => $refund->decliner?->name, 'decline_reason' => $refund->decline_reason,
                ];
            });

        return Inertia::render('admin/RefundRequests', ['requests' => $requests, 'selectedRefund' => $selection]);
    }

    public function approve(Request $request, CasePaymentRefund $refund, CaseRefundService $refunds)
    {
        abort_unless($refunds->canApprove($request->user()), 403);
        abort_unless($this->cases()->whereKey($refund->id)->exists(), 404);
        $refunds->approve($request->user(), $refund);

        return to_route('refund-requests.index', ['refund' => $refund->id]);
    }

    public function decline(Request $request, CasePaymentRefund $refund, CaseRefundService $refunds)
    {
        abort_unless($refunds->canApprove($request->user()), 403);
        abort_unless($this->cases()->whereKey($refund->id)->exists(), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $refunds->decline($request->user(), $refund, trim($data['reason']));

        return to_route('refund-requests.index', ['refund' => $refund->id]);
    }
}
