<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\LeadDocument;
use App\Services\PaymentProofService;
use Illuminate\Http\Request;

class PaymentProofController extends Controller
{
    public function options(Request $request, Lead $lead, LeadDocument $document, PaymentProofService $proofs)
    {
        abort_unless($proofs->canRead($request->user(), $lead), 403);
        abort_unless($document->lead_id === $lead->id && $document->source_variant === 'proof_of_payment', 404);

        $options = $proofs->reviewOptions($document);
        if ($proofs->canRelink($request->user())) {
            $options['relink'] = $proofs->relinkOptions($document, $options);
        }

        return response()->json(array_merge($options, ['can_review' => $proofs->canReview($request->user()), 'today' => now()->toDateString()]))
            ->header('Cache-Control', 'private, no-store');
    }

    public function relink(Request $request, Lead $lead, LeadDocument $document, PaymentProofService $proofs)
    {
        abort_unless($proofs->canRelink($request->user()), 403);
        abort_unless($document->lead_id === $lead->id && $document->source_variant === 'proof_of_payment', 404);

        $data = $request->validate([
            'current_receipt' => ['required', 'string', 'max:32', 'regex:/^(?:ledger:)?[1-9][0-9]*$/D'],
            'receipt' => ['required', 'string', 'max:32', 'regex:/^(?:ledger:)?[1-9][0-9]*$/D'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $proofs->relink($request->user(), $document, $data['current_receipt'], $data['receipt'], trim($data['reason']));

        return $this->options($request, $lead, $document->fresh(), $proofs);
    }

    public function destroy(Request $request, Lead $lead, LeadDocument $document, PaymentProofService $proofs)
    {
        abort_unless($proofs->canReview($request->user()) && $proofs->canRead($request->user(), $lead), 403);
        abort_unless($document->lead_id === $lead->id && $document->source_variant === 'proof_of_payment', 404);
        $proofs->deleteProof($request->user(), $document);

        return back()->with('success', 'Payment proof deleted.');
    }
}
