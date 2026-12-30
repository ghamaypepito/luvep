<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\EnglishAssessment;
use App\Models\EnglishClass;
use App\Models\EnglishClassEnrollment;
use App\Models\EnglishInstructor;
use App\Models\EnglishReviewCompletion;
use App\Models\Lead;
use App\Models\LeadStudyPlan;
use App\Services\ClientPathways;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EnglishController extends Controller
{
    private const LEARNER_STAGES = [
        'PTE Review' => 'PTE Review',
        'For PTE Mocktest' => 'PTE Mocktest',
        'For PTE Exam' => 'PTE Test',
    ];

    public function dashboard()
    {
        try {
            $plans = LeadStudyPlan::whereHas('lead');

            // Intake uses Academic labels, while Education also saves the short names.
            $classified = (clone $plans)->select('lead_id', 'created_at', 'english_test_taken')
                ->selectRaw("CASE
                    WHEN UPPER(TRIM(english_test_type)) IN ('IELTS', 'IELTS ACADEMIC') THEN 'ielts'
                    WHEN UPPER(TRIM(english_test_type)) IN ('PTE', 'PTE ACADEMIC') THEN 'pte'
                    WHEN NULLIF(TRIM(english_test_type), '') IS NULL THEN 'unspecified'
                    ELSE 'other'
                END AS family");

            // A learner can have several study plans. Count them once per figure.
            $learnerStats = DB::query()->fromSub($classified, 'plans')
                ->selectRaw("COUNT(DISTINCT CASE WHEN english_test_taken = 1 THEN lead_id END) AS total,
                    COUNT(DISTINCT CASE WHEN english_test_taken = 1 AND created_at BETWEEN ? AND ? THEN lead_id END) AS this_month,
                    COUNT(DISTINCT CASE WHEN english_test_taken = 1 AND family = 'ielts' THEN lead_id END) AS ielts,
                    COUNT(DISTINCT CASE WHEN english_test_taken = 1 AND family = 'pte' THEN lead_id END) AS pte,
                    COUNT(DISTINCT CASE WHEN english_test_taken = 1 AND family = 'other' THEN lead_id END) AS other,
                    COUNT(DISTINCT CASE WHEN english_test_taken = 1 AND family = 'unspecified' THEN lead_id END) AS unspecified,
                    COUNT(DISTINCT CASE WHEN english_test_taken = 0 AND family = 'ielts' THEN lead_id END) AS ielts_pending,
                    COUNT(DISTINCT CASE WHEN english_test_taken = 0 AND family = 'pte' THEN lead_id END) AS pte_pending",
                    [now()->startOfMonth(), now()])
                ->first();

            $recentLearners = $plans->with('lead')
                ->where('english_test_taken', true)
                ->latest()
                ->orderByDesc('id')
                ->limit(8)
                ->get()
                ->map(function ($sp) {
                    $lead = $sp->lead;

                    return [
                        'id' => $sp->id,
                        'lead_id' => optional($lead)->lead_id,
                        'name' => $lead ? trim("{$lead->first_name} {$lead->last_name}") : 'Unknown',
                        'email' => optional($lead)->email,
                        'test_type' => $sp->english_test_type,
                        'test_score' => $sp->score_overall,
                        'test_date' => $sp->english_test_date,
                        'created_at' => $sp->created_at,
                    ];
                });

            $completedReviews = EnglishReviewCompletion::query()
                ->whereHas('lead', fn ($query) => $query->where('is_english_student', true))
                ->with('lead:id,lead_id,first_name,last_name')
                ->latest('recorded_at')
                ->orderByDesc('id')
                ->paginate(10, pageName: 'review_page')
                ->through(fn (EnglishReviewCompletion $review) => [
                    'id' => $review->id,
                    'learner_id' => $review->lead_id,
                    'name' => trim($review->lead->first_name.' '.$review->lead->last_name),
                    'reference' => $review->lead->lead_id,
                    'recorded_at' => $review->recorded_at->toIso8601String(),
                ]);

            return inertia('portal/english/Dashboard', [
                'learnerStats' => $learnerStats,
                'recentLearners' => $recentLearners,
                'completedReviews' => $completedReviews,
            ]);
        } catch (\Throwable $e) {
            Log::error('English dashboard failed', ['error' => $e->getMessage()]);

            return inertia('portal/english/Dashboard', [
                'learnerStats' => null,
                'recentLearners' => collect(),
            ]);
        }
    }

    /**
     * Learners list — every lead flagged is_english_student. Supports a
     * stage filter (Lead::ENGLISH_STAGES) and a free-text search across
     * name / email / phone / lead_id. Paginated server-side.
     */
    public function learners(Request $request)
    {
        $stage  = $request->query('stage');
        $search = trim((string) $request->query('search', ''));

        $learners = Lead::query()
            ->where('is_english_student', true)
            ->with('englishReviewCompletion:id,lead_id,recorded_at')
            ->when($stage, fn ($q) => $q->where('english_stage', $stage))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($qq) use ($search) {
                    $qq->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('lead_id', 'like', "%{$search}%")
                        ->orWhere(function ($names) use ($search) {
                            foreach (preg_split('/\s+/', $search) as $part) {
                                $names->where(fn ($name) => $name
                                    ->where('first_name', 'like', "%{$part}%")
                                    ->orWhere('last_name', 'like', "%{$part}%"));
                            }
                        });
                });
            })
            ->orderByDesc('english_converted_at')
            ->orderByDesc('updated_at')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Lead $l) => [
                'id'            => $l->id,
                'lead_id'       => $l->lead_id,
                'name'          => trim("{$l->first_name} {$l->last_name}") ?: 'Unknown',
                'email'         => $l->email,
                'phone'         => $l->phone,
                'english_stage' => $l->english_stage,
                'converted_at'  => optional($l->english_converted_at)?->toIso8601String(),
                'last_activity' => optional($l->updated_at)?->toIso8601String(),
                'review_recorded_at' => $l->englishReviewCompletion?->recorded_at?->toIso8601String(),
            ]);

        return inertia('portal/english/Learners', [
            'portal'   => 'english',
            'learners' => $learners,
            'stages'   => self::LEARNER_STAGES,
            'legacyStages' => array_values(array_diff(Lead::ENGLISH_STAGES, array_keys(self::LEARNER_STAGES))),
            'filters'  => ['stage' => $stage, 'search' => $search],
        ]);
    }

    public function updateLearnerStage(Request $request, Lead $lead)
    {
        abort_unless($request->user()->is_active, 403);

        $data = $request->validate([
            'stage' => ['required', Rule::in(array_keys(self::LEARNER_STAGES))],
        ]);

        DB::transaction(function () use ($lead, $data) {
            $learner = Lead::where('is_english_student', true)->whereKey($lead->id)->lockForUpdate()->firstOrFail();

            if ($learner->english_stage !== $data['stage']) {
                $learner->english_stage = $data['stage'];
                $learner->pushStageHistory('english', $learner->english_stage, $learner->english_assignee);
                $learner->save();
            }
        });

        return back()->with('success', 'Learner stage updated.');
    }

    public function completeReview(Request $request, Lead $lead)
    {
        abort_unless($request->user()->is_active, 403);

        DB::transaction(function () use ($request, $lead) {
            $learner = Lead::query()->where('is_english_student', true)
                ->whereKey($lead->id)->lockForUpdate()->firstOrFail();
            $review = $learner->englishReviewCompletion()->firstOrCreate([], [
                'recorded_by' => $request->user()->id,
                'recorded_at' => now(),
            ]);
            if ($review->wasRecentlyCreated) {
                ActivityLog::record('english.review_completed', [
                    'description' => 'Marked English Review complete',
                    'properties' => ['subject_type' => 'Lead', 'subject_id' => $learner->id],
                ]);
            }
        });

        return back()->with('success', 'English Review marked complete.');
    }

    public function storeLearner(Request $request, ClientPathways $pathways)
    {
        abort_unless($request->user()->is_active, 403);
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:190'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^\+?(?:[(). -]*\d){7,16}[(). -]*$/'],
        ]);
        $email = filled($data['email'] ?? null) ? strtolower(trim($data['email'])) : null;
        $phone = filled($data['phone'] ?? null) ? preg_replace('/\D/', '', $data['phone']) : null;

        try {
            $learner = Cache::lock('english-learner-creation', 15)->block(5, function () use ($request, $pathways, $data, $email, $phone) {
                $possibleMatch = ($email !== null || $phone !== null) && Lead::withTrashed()
                    ->where(function ($query) use ($email, $phone) {
                        if ($email !== null) {
                            $query->whereRaw('LOWER(TRIM(email)) = ?', [$email]);
                        }
                        if ($phone !== null) {
                            $query->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '+', ''), '-', ''), '(', ''), ')', ''), '.', '') = ?", [$phone]);
                        }
                    })->exists();
                if ($possibleMatch) {
                    throw ValidationException::withMessages(['identity' => 'A record already uses this email or phone. Verify the original profile and use Add pathway there. Ask an admin to check if you cannot open it.']);
                }

                return DB::transaction(function () use ($request, $pathways, $data, $email) {
                    $stage = $pathways->definitions()['english']['default_stage'];
                    $learner = Lead::create([
                        'lead_id' => Lead::generateLeadId(),
                        'first_name' => $data['first_name'],
                        'last_name' => $data['last_name'] ?? '',
                        'email' => $email,
                        'phone' => $data['phone'] ?? null,
                        'is_english_student' => true,
                        'english_stage' => $stage,
                        'english_converted_at' => now(),
                        'english_converted_by' => $request->user()->id,
                    ]);
                    $learner->pushStageHistory('english', $stage, null);
                    $learner->saveQuietly();
                    $learner->recordStaffActivity('Added English learner');

                    return $learner;
                });
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['identity' => 'Another learner is being saved. Please try again.']);
        }

        return redirect()->route('portal.english.leads.show', ['id' => $learner->id])
            ->with('success', 'English learner added.');
    }

    // ─── Classes ──────────────────────────────────────────────────────────

    /**
     * Class list. Enrollments are embedded per class so the detail modal
     * has everything client-side (class counts are small). Supports a
     * status filter.
     */
    public function classes(Request $request, $focusId = null)
    {
        $status = $request->query('status');

        $classes = EnglishClass::query()
            ->with([
                'instructor:id,name',
                'englishInstructor:id,name',
                'enrollments.lead:id,first_name,last_name,email,lead_id',
            ])
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderByDesc('starts_at')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (EnglishClass $c) => $this->serializeClass($c));

        return inertia('portal/english/Classes', [
            'portal'            => 'english',
            'classes'           => $classes,
            'statuses'          => EnglishClass::STATUSES,
            'instructorOptions' => EnglishInstructor::orderBy('name')->orderBy('id')->get(['id', 'name']),
            'learnerOptions'    => $this->learnerOptions(),
            'filters'           => ['status' => $status],
            'focusClassId'      => $focusId ? (int) $focusId : null,
        ]);
    }

    public function showClass(Request $request, $id)
    {
        // Deep-link to a single class — renders the list with that class's
        // detail modal opened.
        return $this->classes($request, $id);
    }

    public function storeClass(Request $request)
    {
        $data = $this->validateClass($request);
        $class = EnglishClass::create($data);

        return back()->with('success', "Class \"{$class->name}\" created.");
    }

    public function updateClass(Request $request, $id)
    {
        $class = EnglishClass::findOrFail($id);
        $data = $this->validateClass($request);
        if (array_key_exists('english_instructor_id', $data)) {
            $data['instructor_id'] = null;
        }
        $class->update($data);

        return back()->with('success', "Class \"{$class->name}\" updated.");
    }

    public function destroyClass($id)
    {
        $class = EnglishClass::findOrFail($id);
        $class->delete(); // soft delete

        return back()->with('success', 'Class removed.');
    }

    public function enrollLearner(Request $request, $id)
    {
        $class = EnglishClass::findOrFail($id);

        $data = $request->validate([
            // The lead must exist AND be flagged is_english_student.
            'lead_id' => [
                'required',
                Rule::exists('leads', 'id')->where(fn ($q) => $q->where('is_english_student', true)),
            ],
            'notes' => 'nullable|string|max:1000',
        ], [
            'lead_id.exists' => 'That learner is not an English student.',
        ]);

        EnglishClassEnrollment::firstOrCreate(
            ['english_class_id' => $class->id, 'lead_id' => $data['lead_id']],
            ['status' => 'active', 'enrolled_at' => now(), 'notes' => $data['notes'] ?? null],
        );

        return back()->with('success', 'Learner enrolled.');
    }

    public function withdrawLearner($id, $enrollmentId)
    {
        $enrollment = EnglishClassEnrollment::where('english_class_id', $id)
            ->findOrFail($enrollmentId);
        $enrollment->delete();

        return back()->with('success', 'Learner withdrawn from class.');
    }

    private function validateClass(Request $request): array
    {
        return $request->validate([
            'name'          => 'required|string|max:191',
            'description'   => 'nullable|string|max:5000',
            'english_instructor_id' => ['sometimes', 'nullable', 'integer', Rule::exists('english_instructors', 'id')],
            'schedule_text' => 'nullable|string|max:191',
            'location'      => 'nullable|string|max:1000',
            'capacity'      => 'nullable|integer|min:0|max:1000',
            'status'        => ['required', Rule::in(EnglishClass::STATUSES)],
            'starts_at'     => 'nullable|date',
            'ends_at'       => 'nullable|date|after_or_equal:starts_at',
        ]);
    }

    private function serializeClass(EnglishClass $c): array
    {
        return [
            'id'             => $c->id,
            'name'           => $c->name,
            'description'    => $c->description,
            'english_instructor_id' => $c->english_instructor_id,
            'instructor'     => $c->englishInstructor?->name ?? $c->instructor?->name,
            'legacy_instructor' => $c->english_instructor_id === null ? $c->instructor?->name : null,
            'schedule_text'  => $c->schedule_text,
            'location'       => $c->location,
            'capacity'       => $c->capacity,
            'status'         => $c->status,
            'starts_at'      => optional($c->starts_at)?->toDateString(),
            'ends_at'        => optional($c->ends_at)?->toDateString(),
            'enrolled_count' => $c->enrollments->count(),
            'enrollments'    => $c->enrollments->map(fn (EnglishClassEnrollment $e) => [
                'id'          => $e->id,
                'lead_id'     => $e->lead_id,
                'name'        => $e->lead ? trim("{$e->lead->first_name} {$e->lead->last_name}") : 'Unknown',
                'email'       => optional($e->lead)->email,
                'status'      => $e->status,
                'enrolled_at' => optional($e->enrolled_at)?->toIso8601String(),
            ])->values(),
        ];
    }

    /** English learners available to enroll / record assessments against. */
    private function learnerOptions()
    {
        return Lead::query()
            ->where('is_english_student', true)
            ->orderBy('first_name')
            ->get(['id', 'first_name', 'last_name', 'email', 'lead_id'])
            ->map(fn (Lead $l) => [
                'id'      => $l->id,
                'lead_id' => $l->lead_id,
                'name'    => trim("{$l->first_name} {$l->last_name}") ?: 'Unknown',
                'email'   => $l->email,
            ]);
    }

    // ─── Assessments ──────────────────────────────────────────────────────

    /**
     * Assessment list with type / date-range / learner-search filters and
     * top-line stats (this month, average overall score, pass rate).
     */
    public function assessments(Request $request)
    {
        $type     = $request->query('type');
        $dateFrom = $request->query('date_from');
        $dateTo   = $request->query('date_to');
        $search   = trim((string) $request->query('search', ''));

        $base = EnglishAssessment::query()
            ->with(['lead:id,first_name,last_name,email,lead_id', 'englishClass:id,name', 'administrator:id,name'])
            ->when($type, fn ($q) => $q->where('assessment_type', $type))
            ->when($dateFrom, fn ($q) => $q->whereDate('assessment_date', '>=', $dateFrom))
            ->when($dateTo, fn ($q) => $q->whereDate('assessment_date', '<=', $dateTo))
            ->when($search !== '', fn ($q) => $q->whereHas('lead', function ($qq) use ($search) {
                $qq->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            }));

        $assessments = (clone $base)
            ->orderByDesc('assessment_date')
            ->orderByDesc('id')
            ->get()
            ->map(fn (EnglishAssessment $a) => $this->serializeAssessment($a));

        // Stats are computed across the *unfiltered* dataset so the header
        // reflects the whole programme, not the current filter view.
        $all = EnglishAssessment::query();
        $stats = [
            'this_month'   => (clone $all)->whereDate('assessment_date', '>=', now()->startOfMonth())->count(),
            'average_score' => round((float) (clone $all)->whereNotNull('overall_score')->avg('overall_score'), 1),
            'pass_rate'    => $this->passRate(),
            'total'        => (clone $all)->count(),
        ];

        return inertia('portal/english/Assessments', [
            'portal'         => 'english',
            'assessments'    => $assessments,
            'stats'          => $stats,
            'types'          => EnglishAssessment::TYPES,
            'learnerOptions' => $this->learnerOptions(),
            'classOptions'   => EnglishClass::orderByDesc('created_at')->get(['id', 'name']),
            'filters'        => ['type' => $type, 'date_from' => $dateFrom, 'date_to' => $dateTo, 'search' => $search],
        ]);
    }

    public function showAssessment($id)
    {
        $a = EnglishAssessment::with(['lead:id,first_name,last_name,email,lead_id', 'englishClass:id,name', 'administrator:id,name'])
            ->findOrFail($id);

        return response()->json(['assessment' => $this->serializeAssessment($a)]);
    }

    public function storeAssessment(Request $request)
    {
        $data = $this->validateAssessment($request);
        $data['administered_by'] = $data['administered_by'] ?? auth()->id();
        EnglishAssessment::create($data);

        return back()->with('success', 'Assessment recorded.');
    }

    public function updateAssessment(Request $request, $id)
    {
        $assessment = EnglishAssessment::findOrFail($id);
        $assessment->update($this->validateAssessment($request));

        return back()->with('success', 'Assessment updated.');
    }

    public function destroyAssessment($id)
    {
        EnglishAssessment::findOrFail($id)->delete(); // soft delete

        return back()->with('success', 'Assessment removed.');
    }

    private function validateAssessment(Request $request): array
    {
        // PTE-style scores run 0–90; "other" (e.g. IELTS) runs 0–9.
        $max = $request->input('assessment_type') === 'other' ? 9 : 90;
        $score = "nullable|numeric|min:0|max:{$max}";

        return $request->validate([
            'lead_id' => [
                'required',
                Rule::exists('leads', 'id')->where(fn ($q) => $q->where('is_english_student', true)),
            ],
            'english_class_id' => 'nullable|exists:english_classes,id',
            'assessment_type'  => ['required', Rule::in(EnglishAssessment::TYPES)],
            'assessment_date'  => 'required|date',
            'overall_score'    => $score,
            'reading_score'    => $score,
            'writing_score'    => $score,
            'listening_score'  => $score,
            'speaking_score'   => $score,
            'passed'           => 'nullable|boolean',
            'notes'            => 'nullable|string|max:5000',
            'administered_by'  => 'nullable|exists:users,id',
        ], [
            'lead_id.exists' => 'That learner is not an English student.',
        ]);
    }

    private function passRate(): ?float
    {
        $graded = EnglishAssessment::whereNotNull('passed')->count();
        if ($graded === 0) {
            return null;
        }
        $passed = EnglishAssessment::where('passed', true)->count();

        return round($passed / $graded * 100, 1);
    }

    private function serializeAssessment(EnglishAssessment $a): array
    {
        return [
            'id'               => $a->id,
            'lead_id'          => $a->lead_id,
            'learner'          => $a->lead ? trim("{$a->lead->first_name} {$a->lead->last_name}") : 'Unknown',
            'email'            => optional($a->lead)->email,
            'english_class_id' => $a->english_class_id,
            'class_name'       => optional($a->englishClass)->name,
            'assessment_type'  => $a->assessment_type,
            'assessment_date'  => optional($a->assessment_date)?->toDateString(),
            'overall_score'    => $a->overall_score,
            'reading_score'    => $a->reading_score,
            'writing_score'    => $a->writing_score,
            'listening_score'  => $a->listening_score,
            'speaking_score'   => $a->speaking_score,
            'passed'           => $a->passed,
            'notes'            => $a->notes,
            'administered_by'  => optional($a->administrator)->name,
        ];
    }
}
