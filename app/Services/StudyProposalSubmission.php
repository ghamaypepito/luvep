<?php

namespace App\Services;

use App\Models\Lead;

class StudyProposalSubmission
{
    public function save(Lead $lead, array $validated, ?int $staffId, bool $newProposal = false): array
    {
        // Uniquify + reindex so the JSON stays clean regardless of
        // client-side ordering / duplicates.
        $ids = array_values(array_unique(array_map('intval', $validated['program_ids'] ?? [])));

        // Keep only reasons for programs that are actually in the shortlist,
        // keyed by (string) program id, trimmed, blanks dropped.
        $reasons = [];
        foreach (($validated['reasons'] ?? []) as $pid => $text) {
            $pid = (int) $pid;
            $text = trim((string) $text);
            if ($text !== '' && in_array($pid, $ids, true)) {
                $reasons[(string) $pid] = $text;
            }
        }

        // Legacy safety: a lead whose active proposal predates versioning
        // has no history row yet. Snapshot that existing shortlist BEFORE
        // overwriting so it isn't lost the first time it's touched.
        $existing = is_array($lead->proposed_program_ids)
            ? array_values(array_map('intval', $lead->proposed_program_ids))
            : [];
        if (! empty($existing) && ! $lead->proposals()->exists()) {
            \App\Models\LeadProposal::create([
                'lead_id' => $lead->id,
                'program_ids' => $existing,
                'reasons' => $lead->proposed_program_reasons,
                'created_by' => null,
            ]);
        }

        // A genuinely new/different proposal (not a no-op re-save of the
        // same set) supersedes the current one.
        $latest = $lead->proposals()->first();
        $latestIds = $latest ? array_values(array_map('intval', $latest->program_ids ?? [])) : null;
        $isNewVersion = ! empty($ids) && ($newProposal || $latestIds !== $ids);

        if ($isNewVersion) {
            // Freeze the current selection onto the version being
            // superseded, so history keeps "what they'd chosen", then
            // start the new proposal with NOTHING selected by default.
            if ($latest && $lead->preferred_program_id) {
                $latest->update(['selected_program_id' => (int) $lead->preferred_program_id]);
            }
            $lead->preferred_program_id = null;
            $lead->preferred_program_chosen_at = null;
        }

        if ($newProposal) {
            // A fresh CRM submission needs its own fee checks and reviewer notes.
            $lead->proposed_program_meta = null;
        }
        $lead->proposed_program_ids = $ids ?: null;
        $lead->proposed_program_reasons = $reasons ?: null;

        // Study proposals now go through verification (Dinah's Program
        // Verification module) before they reach the client. Saving a
        // non-empty shortlist submits it as PENDING — it stays hidden on the
        // tracker and no email fires until it's approved. Clearing resets it.
        if (! empty($ids)) {
            $lead->proposal_review = [
                'status' => 'pending',
                'submitted_at' => now()->toIso8601String(),
                'submitted_by' => $staffId,
            ];
        } else {
            $lead->proposal_review = null;
        }
        $lead->save();

        // Snapshot the new version. Clearing (empty list) only resets the
        // active shortlist — it never adds a history row.
        if ($isNewVersion) {
            \App\Models\LeadProposal::create([
                'lead_id' => $lead->id,
                'program_ids' => $ids,
                'reasons' => $reasons ?: null,
                'created_by' => $staffId,
            ]);
        }

        return $ids;
    }
}
