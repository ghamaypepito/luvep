<?php

namespace App\Http\Controllers\Portal\Accommodation;

use App\Http\Controllers\Controller;
use App\Services\Accommodation\DuplicateIntakeReview;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class IntakeReviewController extends Controller
{
    private function authorizeStaff(Request $request): void
    {
        $user = $request->user();
        abort_unless($user->is_active && ($user->isAdmin() || $user->hasRole('accommodation'))
            && ! $request->attributes->get('user_view_actor'), 403);
    }

    public function renewals(Request $request)
    {
        $this->authorizeStaff($request);

        return inertia('portal/accommodation/RenewalRequests', [
            'requests' => DB::table('accommodation_renewal_requests')->whereNull('reviewed_at')
                ->orderByDesc('id')->paginate(20),
        ]);
    }

    public function reviewRenewal(Request $request, int $inquiry)
    {
        $this->authorizeStaff($request);
        DB::table('accommodation_renewal_requests')->where('id', $inquiry)->whereNull('reviewed_at')->update([
            'reviewed_at' => now(), 'reviewed_by' => $request->user()->id, 'updated_at' => now(),
        ]);

        return back()->with('success', 'Renewal request marked reviewed.');
    }

    public function duplicates(Request $request, DuplicateIntakeReview $review)
    {
        $this->authorizeStaff($request);
        $data = $request->validate(['page' => 'nullable|integer|min:1|max:10000', 'search' => 'nullable|string|max:150']);

        return inertia('portal/accommodation/DuplicateReview', $review->reviewPage((int) ($data['page'] ?? 1), trim($data['search'] ?? '')));
    }

    public function reviewDuplicate(Request $request, DuplicateIntakeReview $review)
    {
        $this->authorizeStaff($request);
        $key = 'regex:/^(tenant|application|enquiry)-[1-9][0-9]{0,17}$/';
        $data = $request->validate([
            'first' => ['required', $key], 'second' => ['required', 'different:first', $key],
            'decision' => 'required|in:merged,dismissed',
            'confirm' => 'exclude_unless:decision,merged|required|accepted',
            'search' => 'nullable|string|max:150',
        ]);
        $pair = [$data['first'], $data['second']];
        sort($pair, SORT_STRING);
        $first = $review->find($pair[0]);
        $second = $review->find($pair[1]);
        if (! $first || ! $second || ! $review->reasons($first, $second)) {
            throw ValidationException::withMessages(['decision' => 'This match has changed. Refresh the review list.']);
        }
        $added = DB::table('accommodation_duplicate_reviews')->insertOrIgnore([
            'first_record' => $pair[0], 'second_record' => $pair[1], 'decision' => $data['decision'],
            'reviewed_by' => $request->user()->id, 'reviewer' => $request->user()->name,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if (! $added) {
            throw ValidationException::withMessages(['decision' => 'A staff member already reviewed this pair. Refresh the review list.']);
        }

        return to_route('portal.accommodation.duplicate-review', array_intersect_key($data, ['search' => true]))->with('success', 'Review saved.');
    }
}
