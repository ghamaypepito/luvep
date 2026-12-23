<?php

namespace App\Http\Controllers;

use App\Models\CasePaymentRefund;
use App\Models\Lead;
use App\Services\CaseRefundService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class CaseRefundController extends Controller
{
    private function authorizeCase(Request $request, Lead $lead, CaseRefundService $refunds): void
    {
        abort_unless($refunds->canManage($request->user()), 403);
        abort_unless(Lead::whereKey($lead->id)->immigrationCase()->exists(), 404);
    }

    public function index(Request $request, Lead $lead, CaseRefundService $refunds)
    {
        $this->authorizeCase($request, $lead, $refunds);
        $data = $request->validate(['currency' => ['required', 'regex:/^[A-Z]{3}$/D']]);

        return response()->json($refunds->details($lead, $data['currency']))->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, Lead $lead, CaseRefundService $refunds)
    {
        $this->authorizeCase($request, $lead, $refunds);
        $data = $request->validate([
            'invoice_id' => ['required', 'integer', 'min:1'],
            'receipt' => ['required', 'string', 'max:32', 'regex:/^(case|ledger):[1-9][0-9]*$/D'],
            'request_key' => ['required', 'uuid'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999999.99'],
            'currency' => ['required', 'regex:/^[A-Z]{3}$/D'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        return response()->json(['id' => $refunds->reserve($request->user(), $lead, $data)->id], 201);
    }

    public function complete(Request $request, Lead $lead, CasePaymentRefund $refund, CaseRefundService $refunds)
    {
        $this->authorizeCase($request, $lead, $refunds);
        abort_unless($refund->invoice->lead_id === $lead->id, 404);

        $data = $request->validate([
            'refunded_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'transfer_reference' => ['nullable', 'required_without:proof', 'string', 'max:160'],
            'proof' => ['nullable', 'required_without:transfer_reference', 'file', 'mimes:pdf,png,jpg,jpeg,webp', 'max:8192'],
        ]);
        $refunds->complete($request->user(), $refund, $data);

        return response()->noContent();
    }

    public function proof(Request $request, Lead $lead, CasePaymentRefund $refund, CaseRefundService $refunds)
    {
        $this->authorizeCase($request, $lead, $refunds);
        abort_unless($refund->invoice->lead_id === $lead->id && $refund->proof_path, 404);
        abort_unless(Storage::disk('local')->exists($refund->proof_path), 404);

        return Storage::disk('local')->download($refund->proof_path, 'refund-proof-'.basename($refund->proof_path), [
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
