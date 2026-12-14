<?php

namespace App\Http\Controllers\Immigration;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Services\Reports\ImmigrationLeadFollowUps;
use App\Services\Reports\ReportPeriod;
use App\Support\LeadDiscussionAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LeadFollowUpController extends Controller
{
    private function authorizedLead(Request $request, int $id): Lead
    {
        $lead = Lead::inLeadPipeline()->findOrFail($id);
        abort_unless(LeadDiscussionAccess::staffCanDiscuss($request->user(), $lead), 403);

        return $lead;
    }

    private function validatedActivity(Request $request): array
    {
        return $request->validate([
            'day' => ['required', 'integer', Rule::in(ImmigrationLeadFollowUps::DAYS)],
            'channel' => ['required', Rule::in(array_keys(ImmigrationLeadFollowUps::CHANNELS))],
            'activity' => ['required', Rule::in(array_keys(ImmigrationLeadFollowUps::ACTIVITIES))],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(ReportPeriod::TIMEZONE)->toDateString()],
            'details' => ['nullable', 'string', 'max:1800'],
        ]);
    }

    private function reportFields(array $data): array
    {
        return [
            'follow_up_on' => $data['date'],
            'follow_up_day' => (int) $data['day'],
            'follow_up_channel' => $data['channel'],
            'follow_up_activity' => $data['activity'],
        ];
    }

    public function store(Request $request, int $id): RedirectResponse
    {
        $lead = $this->authorizedLead($request, $id);
        $user = $request->user();
        $data = $this->validatedActivity($request);
        $activity = ImmigrationLeadFollowUps::ACTIVITIES[$data['activity']];
        $channel = ImmigrationLeadFollowUps::CHANNELS[$data['channel']];
        $summary = "Immigration Day {$data['day']} · {$activity} · {$channel} · {$data['date']} (NZ date)";

        $lead->notes()->create([
            'user_id' => $user->id,
            'author_name' => $user->name,
            'author_role' => $user->role,
            'kind' => 'client_contact',
            'body' => $summary.(isset($data['details']) ? "\n".$data['details'] : ''),
            ...$this->reportFields($data),
        ]);

        return back()->with('success', 'Lead follow-up activity recorded.');
    }

    public function classifyNote(Request $request, int $id, int $noteId): RedirectResponse
    {
        $lead = $this->authorizedLead($request, $id);
        $note = $lead->notes()->whereKey($noteId)->firstOrFail();
        abort_unless((int) $note->user_id === (int) $request->user()->id, 403);
        $fields = $this->reportFields($this->validatedActivity($request));

        // Claim the existing note once so repeated submissions cannot create or overwrite an activity.
        $updated = $lead->notes()->whereKey($note->id)->whereNull('follow_up_activity')->update($fields);
        if (! $updated) {
            $note->refresh();
            if ($note->follow_up_activity !== $fields['follow_up_activity']
                || $note->follow_up_day !== $fields['follow_up_day']
                || $note->follow_up_channel !== $fields['follow_up_channel']
                || $note->follow_up_on?->toDateString() !== $fields['follow_up_on']) {
                throw ValidationException::withMessages(['activity' => 'This note is already recorded in the report.']);
            }
        }

        return back()->with('success', 'Lead follow-up activity recorded.');
    }
}
