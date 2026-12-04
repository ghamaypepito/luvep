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

class LeadFollowUpController extends Controller
{
    public function store(Request $request, int $id): RedirectResponse
    {
        $lead = Lead::inLeadPipeline()->findOrFail($id);
        $user = $request->user();
        abort_unless(LeadDiscussionAccess::staffCanDiscuss($user, $lead), 403);

        $data = $request->validate([
            'day' => ['required', 'integer', Rule::in(ImmigrationLeadFollowUps::DAYS)],
            'channel' => ['required', Rule::in(array_keys(ImmigrationLeadFollowUps::CHANNELS))],
            'activity' => ['required', Rule::in(array_keys(ImmigrationLeadFollowUps::ACTIVITIES))],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(ReportPeriod::TIMEZONE)->toDateString()],
            'details' => ['nullable', 'string', 'max:1800'],
        ]);

        $activity = ImmigrationLeadFollowUps::ACTIVITIES[$data['activity']];
        $channel = ImmigrationLeadFollowUps::CHANNELS[$data['channel']];
        $summary = "Immigration Day {$data['day']} · {$activity} · {$channel} · {$data['date']} (NZ date)";

        $lead->notes()->create([
            'user_id' => $user->id,
            'author_name' => $user->name,
            'author_role' => $user->role,
            'kind' => 'client_contact',
            'body' => $summary.(isset($data['details']) ? "\n".$data['details'] : ''),
            'follow_up_on' => $data['date'],
            'follow_up_day' => $data['day'],
            'follow_up_channel' => $data['channel'],
            'follow_up_activity' => $data['activity'],
        ]);

        return back()->with('success', 'Lead follow-up activity recorded.');
    }
}
