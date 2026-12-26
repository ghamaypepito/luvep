<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

// Shared by the admin queues and CRM. Notification delivery belongs to the caller.
class VerificationApproval
{
    public static function proposal(Lead $lead, User $approver, bool $verifyAll, bool $sendEmail): void
    {
        $review = is_array($lead->proposal_review) ? $lead->proposal_review : [];
        abort_unless(in_array($review['status'] ?? null, ['pending', 'verified'], true), 422, 'This proposal cannot be approved.');

        if ($verifyAll) {
            // Confirm every shortlisted program (fee + status) in one action.
            $ids = array_map('strval', is_array($lead->proposed_program_ids) ? $lead->proposed_program_ids : []);
            $meta = is_array($lead->proposed_program_meta) ? $lead->proposed_program_meta : [];
            foreach ($ids as $pid) {
                $meta[$pid] = array_merge(is_array($meta[$pid] ?? null) ? $meta[$pid] : [], [
                    'status' => 'verified', 'fee_confirmed' => true,
                ]);
            }
            $lead->proposed_program_meta = $meta ?: null;
            if (($review['status'] ?? null) === 'pending') {
                $review['verified_at'] = now()->toIso8601String();
                $review['verified_by'] = $approver->id;
            }
        }

        $review['status'] = 'approved';
        $review['approved_at'] = now()->toIso8601String();
        $review['approved_by'] = $approver->id;
        $review['emailed'] = $sendEmail;
        unset($review['changes_requested']);
        $lead->proposal_review = $review;
        $lead->saveOrFail();
    }

    // Call inside a transaction with a locked lead. Return the file by reference
    // so the caller can remove it even if a later database write fails.
    public static function agreement(Lead $lead, User $approver, bool $verifyAll, bool $sendEmail, ?LeadDocument &$issued): void
    {
        $review = is_array($lead->consultancy_review) ? $lead->consultancy_review : [];
        abort_unless(in_array($review['status'] ?? null, ['pending', 'verified'], true), 422, 'This agreement cannot be approved.');
        if (ConsultancyReviewService::isEducationConsultancy($review['scenario'] ?? null)) {
            abort_unless($approver->is_active && $approver->isAdmin(), 403, 'An authorized admin must approve this agreement.');
        }

        if ($verifyAll) {
            $meta = is_array($review['items'] ?? null) ? $review['items'] : [];
            foreach ($meta as $key => $item) {
                $meta[$key] = array_merge(is_array($item) ? $item : [], ['status' => 'verified']);
            }
            $review['items'] = $meta;
            if ($review['status'] === 'pending') {
                $review['verified_at'] = now()->toIso8601String();
                $review['verified_by'] = $approver->id;
            }
        }

        $issued = ConsultancyReviewService::generatePdf(
            app(\App\Services\AgreementGenerator::class),
            $lead,
            $review['scenario'] ?? null,
            ConsultancyReviewService::overridesForGeneration($review),
        );

        $disk = Storage::disk('local');
        if (! $disk->exists($issued->file_path) || $disk->size($issued->file_path) !== $issued->size) {
            throw new \RuntimeException('The issued PDF did not save.');
        }

        $review['status'] = 'approved';
        $review['approved_at'] = now()->toIso8601String();
        $review['approved_by'] = $approver->id;
        $review['emailed'] = $sendEmail;
        unset($review['changes_requested']);
        $review['document_id'] = $issued->id;
        ConsultancyReviewService::storeReview($lead, ConsultancyReviewService::key($review), $review);
        if ($lead->status !== 'Consultancy Agreement Signed') {
            $lead->status = 'Consultancy Agreement Sent';
        }
        $lead->saveOrFail();
    }
}
