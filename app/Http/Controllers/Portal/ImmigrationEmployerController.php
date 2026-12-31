<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Mail\EmployerEngagementDocumentsMail;
use App\Models\ActivityLog;
use App\Models\ImmigrationEmployer;
use App\Models\ImmigrationEmployerDocument;
use App\Models\ImmigrationEmployerDocumentDraft;
use App\Models\ImmigrationJobCheck;
use App\Models\User;
use App\Models\VisaType;
use App\Services\Immigration\EmployerEngagementDocuments;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ImmigrationEmployerController extends Controller
{
    private const STAFF_ROLES = ['immigration', User::ROLE_IMMIGRATION_MANAGER, User::ROLE_IMMIGRATION_ADVISER];

    private const ASSIGNEE_ROLES = [...self::STAFF_ROLES, User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN];

    private const DOCUMENT_DISK = 'employer_private';

    public function directory(Request $request, ?int $employer = null)
    {
        $user = $this->staff($request);
        $canManage = $this->canManage($user);
        $query = ImmigrationEmployer::query();
        $stages = ImmigrationEmployer::STAGES + ImmigrationEmployer::LEGACY_STAGES;
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'stage' => ['nullable', Rule::in(array_keys($stages))],
            'priority' => ['nullable', Rule::in([...array_keys(ImmigrationEmployer::PRIORITIES), 'none'])],
            'assignment' => ['nullable', 'regex:/^(?:mine|unassigned|[1-9][0-9]{0,17})$/D'],
            'view' => ['nullable', Rule::in(['archived', 'documents', 'files', 'edit'])],
            'tab' => ['nullable', Rule::in(['overview', 'company', 'contacts', 'documents', 'job-checks', 'activity'])],
            'sort' => ['nullable', Rule::in(['employer', 'stage', 'updated'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);
        $search = $filters['search'] ?? '';
        $stage = $filters['stage'] ?? null;
        $priority = $filters['priority'] ?? null;
        $assignment = $filters['assignment'] ?? null;
        $view = $filters['view'] ?? null;
        $sort = $filters['sort'] ?? 'employer';
        $direction = $filters['direction'] ?? 'asc';
        $profile = $employer === null ? null : (clone $query)->with(['referrer:id,name', 'updater:id,name'])
            ->withExists(['portalAccount' => fn (Builder $account) => $account->withTrashed()])->findOrFail($employer);
        $cases = ImmigrationJobCheck::query();
        $files = $this->documents($user);
        $counts = $viewCounts = null;
        if (! $profile) {
            $query
                ->when($assignment, fn (Builder $records) => $assignment === 'unassigned'
                    ? $records->whereNull('referred_to')
                    : $records->where('referred_to', $assignment === 'mine' ? $user->id : (int) $assignment))
                ->when($search !== '', fn (Builder $records) => $records->where(function (Builder $matches) use ($search) {
                    $term = '%'.$search.'%';
                    $matches->where('legal_name', 'like', $term)
                        ->orWhere('trading_name', 'like', $term)
                        ->orWhere('employer_identifier', 'like', $term);
                }));
            $counts = $this->directoryCounts((clone $query)->whereNull('archived_at'));
            $query
                ->when($stage, fn (Builder $records) => $records->where('stage', $stage))
                ->when($priority, fn (Builder $records) => $priority === 'none'
                    ? $records->whereNull('priority') : $records->where('priority', $priority));
            $viewCounts = [
                'active' => (clone $query)->whereNull('archived_at')->count(),
                'archived' => (clone $query)->whereNotNull('archived_at')->count(),
            ];
        }

        return inertia('portal/immigration/EmployerDirectory', [
            'employer' => $profile,
            'employers' => $profile ? null : $query
                ->select('id', 'legal_name', 'trading_name', 'employer_identifier', 'stage', 'priority', 'referred_to',
                    'updated_by', 'update_summary', 'archived_at', 'updated_at', 'contact_email', 'portal_requested_at')
                ->with(['referrer:id,name', 'updater:id,name'])
                ->withExists(['portalAccount' => fn (Builder $account) => $account->withTrashed()])
                ->selectSub($cases->selectRaw('count(*)')->whereColumn('employer_id', 'immigration_employers.id'), 'job_checks_count')
                ->selectSub((clone $files)->selectRaw('count(*)')->whereColumn('employer_id', 'immigration_employers.id'), 'file_count')
                ->when($view === 'archived', fn (Builder $records) => $records->whereNotNull('archived_at'),
                    fn (Builder $records) => $records->whereNull('archived_at'))
                ->tap(fn (Builder $records) => $this->sortDirectory($records, $sort, $direction, array_keys($stages)))
                ->paginate(25)->withQueryString(),
            'jobChecks' => $profile ? ImmigrationJobCheck::where('employer_id', $profile->id)
                ->select('id', 'role_title', 'stage', 'assigned_to')->with('assignee:id,name')
                ->latest('id')->paginate(25)->withQueryString() : null,
            'documents' => $profile ? $this->documents($user)->where('employer_id', $profile->id)
                ->whereNull('job_check_id')->latest('id')->get() : [],
            'fileHistory' => $profile && $view === 'files' ? (clone $files)->where('employer_id', $profile->id)
                ->latest('id')->paginate(25)->withQueryString() : null,
            'employerActivity' => $profile ? ActivityLog::query()
                ->where('properties->employer_id', $profile->id)
                ->whereNull('properties->job_check_id')
                ->whereIn('action', [
                    'immigration_employer.details_updated', 'immigration_employer.stage_changed',
                    'immigration_employer.referral_updated', 'immigration_employer.archive_updated',
                    'immigration_employer.document_uploaded', 'immigration_employer.portal_requested',
                ])->latest('id')->limit(20)->get(['id', 'action', 'description', 'actor_name', 'created_at']) : [],
            'search' => $search,
            'stageFilter' => $stage,
            'priorityFilter' => $priority,
            'assignmentFilter' => $assignment,
            'directoryView' => $view,
            'profileTab' => match ($view) {
                'documents', 'files' => 'documents',
                'edit' => 'company',
                default => $filters['tab'] ?? 'overview',
            },
            'sortColumn' => $sort,
            'sortDirection' => $direction,
            'directoryCounts' => $counts,
            'directoryViewCounts' => $viewCounts,
            'priorities' => ImmigrationEmployer::PRIORITIES,
            'referralStaff' => ! $profile || $canManage ? $this->assignableStaff()->orderBy('name')->get(['id', 'name']) : [],
            'canManage' => $canManage,
            'employerStages' => $stages,
            'employerStageOptions' => ImmigrationEmployer::stageOptions($profile?->stage),
            'jobStages' => ImmigrationJobCheck::STAGES,
            'categories' => ImmigrationEmployerDocument::CATEGORIES,
        ]);
    }

    private function sortDirectory(Builder $records, string $sort, string $direction, array $stages): void
    {
        if ($sort === 'employer') {
            $records->orderBy('legal_name', $direction)->orderBy('id');

            return;
        }

        if ($sort === 'stage') {
            $positions = implode(' ', array_map(fn (int $index) => 'WHEN ? THEN '.$index, array_keys($stages)));
            $unstaged = $direction === 'asc' ? count($stages) : -1;
            $records->orderByRaw("CASE stage {$positions} ELSE ? END {$direction}", [...$stages, $unstaged]);
        } else {
            $records->orderByRaw('CASE WHEN updated_at IS NULL THEN 1 ELSE 0 END')->orderBy('updated_at', $direction);
        }

        $records->orderBy('legal_name')->orderBy('id');
    }

    private function directoryCounts(Builder $records): array
    {
        $rows = $records->selectRaw('stage, priority, count(*) as total')->groupBy('stage', 'priority')->get();
        $stages = array_fill_keys(array_keys(ImmigrationEmployer::STAGES), 0);
        $priorities = array_fill_keys([...array_keys(ImmigrationEmployer::PRIORITIES), 'none'], 0);
        foreach ($rows as $row) {
            $stage = $row->stage ?? 'unstaged';
            $stages[$stage] = ($stages[$stage] ?? 0) + (int) $row->total;
            $priority = $row->priority ?? 'none';
            $priorities[$priority] = ($priorities[$priority] ?? 0) + (int) $row->total;
        }

        return ['stages' => $stages, 'priorities' => $priorities, 'total' => array_sum($stages)];
    }

    public function assignEmployer(Request $request, int $employer)
    {
        $user = $this->staff($request);
        abort_unless($this->canManage($user), 403);
        $data = $request->validate([
            'referred_to' => ['present', 'nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)
                ->whereIn('role', self::ASSIGNEE_ROLES)->whereNull('deleted_at')],
            'expected_referred_to' => ['present', 'nullable', 'integer'],
        ]);

        DB::transaction(function () use ($data, $employer, $user) {
            $record = ImmigrationEmployer::whereNull('archived_at')->lockForUpdate()->findOrFail($employer);
            if ((int) $record->referred_to !== (int) $data['expected_referred_to']) {
                throw ValidationException::withMessages([
                    'referred_to' => 'The referral changed. Refresh the list before assigning it again.',
                ]);
            }
            $record->forceFill(['referred_to' => $data['referred_to'], 'updated_by' => $user->id,
                'update_summary' => $data['referred_to'] ? 'Employer referred' : 'Employer referral cleared'])->save();
            ActivityLog::record('immigration_employer.referral_updated', [
                'description' => $record->update_summary,
                'properties' => ['employer_id' => $record->id],
            ]);
        });

        return back()->with('success', 'Employer referral updated.');
    }

    public function setEmployerArchive(Request $request, int $employer)
    {
        $user = $this->staff($request);
        abort_unless($this->canManage($user), 403);
        $archive = $request->validate(['archived' => ['required', 'boolean']])['archived'];
        DB::transaction(function () use ($employer, $archive, $user) {
            $record = ImmigrationEmployer::lockForUpdate()->findOrFail($employer);
            if ((bool) $record->archived_at !== (bool) $archive) {
                $record->forceFill([
                    'archived_at' => $archive ? now() : null,
                    'updated_by' => $user->id,
                    'update_summary' => $archive ? 'Employer archived' : 'Employer restored',
                ])->save();
                ActivityLog::record('immigration_employer.archive_updated', [
                    'description' => $record->update_summary,
                    'properties' => ['employer_id' => $record->id],
                ]);
            }
        });

        return back()->with('success', $archive ? 'Employer archived.' : 'Employer restored.');
    }

    public function documentIndex(Request $request, string $section)
    {
        $user = $this->staff($request);
        $categories = ImmigrationEmployerDocument::SECTIONS[$section];

        return inertia('portal/immigration/EmployerDocumentIndex', [
            'section' => $section,
            'documents' => $this->documents($user)->whereIn('category', $categories)
                ->with(['employer:id,legal_name', 'jobCheck:id,role_title'])
                ->latest('id')->paginate(25),
            'categories' => ImmigrationEmployerDocument::CATEGORIES,
            'drafts' => $section === 'inz-forms' ? [] : ImmigrationEmployerDocumentDraft::query()
                ->where('kind', $section)->whereNull('sent_at')
                ->where(fn (Builder $drafts) => $drafts->whereIn('job_check_id', $this->composerJobs($user)->select('id'))
                    ->orWhereIn('employer_id', $this->composerEmployers($user)->select('id')))
                ->with(['jobCheck:id,employer_id,role_title', 'jobCheck.employer:id,legal_name', 'employer:id,legal_name'])
                ->latest('updated_at')->paginate(25, ['id', 'job_check_id', 'employer_id'], 'draft_page')->withQueryString(),
            'advisers' => $section === 'engagement' ? $this->assignableStaff()->whereNotNull('iaa_licence_number')
                ->whereDate('iaa_licence_expiry', '>', now()->toDateString())->orderBy('name')
                ->get(['id', 'name', 'iaa_licence_number']) : [],
            'dates' => [
                'issued_date' => now('Pacific/Auckland')->toDateString(),
                'due_date' => now('Pacific/Auckland')->addDays(7)->toDateString(),
            ],
        ]);
    }

    public function storeEmployerDocument(Request $request, int $employer)
    {
        $user = $this->staff($request);
        abort_unless($this->canManage($user), 403);
        $record = $this->employers($user)->findOrFail($employer);

        return $this->storeDocument($request, $record, null, ['accreditation']);
    }

    public function storeCaseDocument(Request $request, int $jobCheck)
    {
        $case = $this->cases($this->staff($request))->with('employer')->findOrFail($jobCheck);
        $categories = array_keys(ImmigrationEmployerDocument::CATEGORIES);

        return $this->storeDocument($request, $case->employer, $case, array_diff($categories, ['accreditation']));
    }

    public function downloadDocument(Request $request, int $document)
    {
        $record = $this->documents($this->staff($request))->findOrFail($document);
        $disk = Storage::disk(self::DOCUMENT_DISK);
        abort_unless($disk->exists($record->storage_path), 404);

        return $disk->download($record->storage_path, $record->original_name, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function storeDocument(Request $request, ImmigrationEmployer $employer, ?ImmigrationJobCheck $case, array $categories)
    {
        $data = $request->validate([
            'category' => ['required', Rule::in($categories)],
            'file' => ['required', 'file', 'max:10240', 'mimes:pdf,docx'],
        ]);
        $path = null;
        try {
            $path = $data['file']->store((string) $employer->id, self::DOCUMENT_DISK);
            if (! $path) {
                throw new \RuntimeException('Employer file storage failed.');
            }

            DB::transaction(function () use ($data, $employer, $case, $path, $request) {
                // Recheck assignment under a lock because a case may have
                // been reassigned while the private file was being written.
                if ($case) {
                    $this->cases($request->user())->lockForUpdate()->findOrFail($case->id);
                }
                $original = basename(str_replace('\\', '/', $data['file']->getClientOriginalName()));
                $original = preg_replace('/[\x00-\x1F\x7F]/', '', $original) ?: 'document';
                $record = ImmigrationEmployerDocument::create([
                    'employer_id' => $employer->id,
                    'job_check_id' => $case?->id,
                    'uploaded_by' => $request->user()->id,
                    'category' => $data['category'],
                    'original_name' => mb_strcut($original, 0, 255),
                    'storage_path' => $path,
                ]);
                $employer->forceFill(['updated_by' => $request->user()->id, 'update_summary' => 'Document added'])->touch();
                ActivityLog::record('immigration_employer.document_uploaded', ['properties' => [
                    'employer_id' => $employer->id, 'job_check_id' => $case?->id,
                    'document_id' => $record->id, 'category' => $record->category,
                ]]);
            });
        } catch (\Throwable $exception) {
            if ($path) {
                Storage::disk(self::DOCUMENT_DISK)->delete($path);
            }
            throw $exception;
        }

        return back()->with('success', 'Employer document saved.');
    }

    public function index(Request $request)
    {
        $user = $this->staff($request);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'document' => ['nullable', Rule::in(['engagement', 'invoice'])],
        ]);
        $documentType = $filters['document'] ?? null;
        $search = $filters['search'] ?? '';
        $jobs = $documentType
            ? $this->cases($user)->whereHas('employer', fn (Builder $employer) => $employer->whereNull('archived_at'))
            : ImmigrationJobCheck::query();
        $jobCheckId = $request->route('jobCheck');
        $case = $jobCheckId === null ? null : (clone $jobs)->with(['employer', 'assignee:id,name'])->findOrFail($jobCheckId);
        $canManage = $this->canManage($user);

        return inertia('portal/immigration/EmployerJobChecks', [
            'jobCheck' => $case,
            'documentType' => $documentType,
            'cases' => $case ? null : $jobs
                ->when($documentType, fn (Builder $query) => $query->doesntHave('engagements'))
                ->select('id', 'employer_id', 'assigned_to', 'role_title', 'stage')
                ->with(['employer:id,legal_name', 'assignee:id,name'])
                ->when($search !== '', function (Builder $query) use ($search) {
                    $term = '%'.$search.'%';
                    $query->where(function (Builder $matches) use ($term) {
                        $matches->where('role_title', 'like', $term)
                            ->orWhereHas('employer', fn (Builder $employer) => $employer->where('legal_name', 'like', $term));
                    });
                })
                ->latest('id')->paginate(25)->withQueryString(),
            'employers' => ($case || $documentType) ? [] : $this->employers($user)->orderBy('legal_name')->get(['id', 'legal_name']),
            'staff' => $canManage ? $this->assignableStaff()->orderBy('name')->get(['id', 'name']) : [],
            'canManage' => $canManage,
            'canEditJobCheck' => $case && ($canManage || (int) $case->assigned_to === $user->id),
            'engagementTotals' => $case?->engagementTotals(),
            'engagement' => $case && ($canManage || (int) $case->assigned_to === $user->id)
                ? $case->engagements()->first()?->summary() : null,
            'engagementAdvisers' => $case && ($canManage || (int) $case->assigned_to === $user->id)
                ? $this->assignableStaff()->whereNotNull('iaa_licence_number')->whereDate('iaa_licence_expiry', '>', now()->toDateString())
                    ->orderBy('name')->get(['id', 'name', 'iaa_licence_number']) : [],
            'engagementDates' => [
                'issued_date' => now('Pacific/Auckland')->toDateString(),
                'due_date' => now('Pacific/Auckland')->addDays(7)->toDateString(),
            ],
            'stages' => ImmigrationJobCheck::STAGES,
            'search' => $search,
            'documents' => $case ? $this->documents($user)->where('job_check_id', $case->id)->latest('id')->get() : [],
            'documentCategories' => array_diff_key(ImmigrationEmployerDocument::CATEGORIES, ['accreditation' => true]),
            'employerStages' => ImmigrationEmployer::stageOptions($case?->employer?->stage),
        ]);
    }

    public function storeEmployer(Request $request)
    {
        $user = $this->staff($request);
        abort_unless($this->canManage($user), 403);

        $data = $request->validate($this->employerRules());
        $data['stage'] ??= ImmigrationEmployer::INITIAL_STAGE;
        $record = new ImmigrationEmployer($data);
        $record->forceFill(['updated_by' => $user->id, 'update_summary' => 'Employer added'])->save();

        return back()->with('success', 'Employer added.');
    }

    public function updateEmployer(Request $request, int $employer)
    {
        abort_unless($this->canManage($this->staff($request)), 403);
        DB::transaction(function () use ($employer, $request) {
            $record = ImmigrationEmployer::lockForUpdate()->findOrFail($employer);
            $data = $request->validate($this->employerRules($record));
            $record->fill($data);
            if ($record->isDirty('stage')) {
                ActivityLog::record('immigration_employer.stage_changed', [
                    'properties' => ['employer_id' => $record->id],
                    'changes' => ['stage' => ['from' => $record->getOriginal('stage'), 'to' => $record->stage]],
                ]);
            }
            if ($record->isDirty()) {
                $record->forceFill(['updated_by' => $request->user()->id,
                    'update_summary' => $record->isDirty('stage') ? 'Employer stage updated' : 'Employer details updated']);
                if (! $record->isDirty('stage')) {
                    ActivityLog::record('immigration_employer.details_updated', ['properties' => ['employer_id' => $record->id]]);
                }
            }
            $record->save();
        });

        return back()->with('success', 'Employer updated.');
    }

    private function employerRules(?ImmigrationEmployer $employer = null): array
    {
        $identifier = Rule::unique('immigration_employers', 'employer_identifier');
        if ($employer) {
            $identifier->ignore($employer);
        }

        return [
            'legal_name' => ['required', 'string', 'max:255'],
            'trading_name' => ['nullable', 'string', 'max:255'],
            'employer_identifier' => ['required', 'string', 'max:64', $identifier],
            'business_activity' => ['nullable', 'string', 'max:5000'],
            'accreditation_type' => ['nullable', Rule::in(['standard', 'high_volume', 'other'])],
            'accreditation_expires_on' => ['nullable', 'date_format:Y-m-d'],
            'approved_positions' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'stage' => ['nullable', Rule::in(array_keys(ImmigrationEmployer::stageOptions($employer?->stage)))],
            'priority' => ['nullable', Rule::in(array_keys(ImmigrationEmployer::PRIORITIES))],
            'internal_notes' => ['nullable', 'string', 'max:10000'],
        ];
    }

    public function storeCase(Request $request)
    {
        $user = $this->staff($request);
        $data = $request->validate($this->caseRules($user, true));
        $employer = $this->employers($user)->findOrFail($data['employer_id']);
        $case = ImmigrationJobCheck::create([
            'employer_id' => $employer->id,
            'created_by' => $user->id,
            'assigned_to' => $data['assigned_to'] ?? $user->id,
            'role_title' => $data['role_title'],
            'stage' => 'intake',
            'details' => [],
        ]);

        return to_route('portal.immigration.employers.job-checks.show', $case)->with('success', 'Job Check created.');
    }

    public function updateCase(Request $request, int $jobCheck)
    {
        $user = $this->staff($request);
        $cases = $this->cases($user);
        (clone $cases)->findOrFail($jobCheck);
        $data = $request->validate($this->caseRules($user, false));

        DB::transaction(function () use ($cases, $data, $jobCheck) {
            $case = $cases->lockForUpdate()->findOrFail($jobCheck);
            $detailsBefore = $case->details;
            $stageBefore = $case->stage;
            $details = array_replace($detailsBefore, $data['details']);
            if ($issued = $case->engagements()->first()) {
                $details['engagement_status'] = $issued->signed_at ? 'signed' : 'sent';
            }
            $case->fill([
                'role_title' => $data['role_title'],
                'stage' => $data['stage'],
                'details' => $details,
            ]);
            if (array_key_exists('assigned_to', $data)) {
                $case->assigned_to = $data['assigned_to'];
            }
            $case->save();
            $changes = [];
            if ($stageBefore !== $case->stage) {
                $changes['stage'] = ['from' => $stageBefore, 'to' => $case->stage];
            }
            foreach (['wage_min', 'wage_max', 'inz1279_status', 'engagement_status', 'invoice_status'] as $field) {
                $before = $detailsBefore[$field] ?? null;
                $after = $case->details[$field] ?? null;
                if ($before !== $after) {
                    $changes[$field] = ['from' => $before, 'to' => $after];
                }
            }
            if ($changes) {
                ActivityLog::record('immigration_employer.job_check_updated', [
                    'properties' => ['employer_id' => $case->employer_id, 'job_check_id' => $case->id],
                    'changes' => $changes,
                ]);
            }
        });

        return back()->with('success', 'Job Check updated.');
    }

    public function saveEngagementPricing(Request $request, int $jobCheck)
    {
        $cases = $this->cases($this->staff($request));
        (clone $cases)->findOrFail($jobCheck);
        $amount = ['required', 'numeric', 'between:0,9999999', 'decimal:0,2'];
        $data = $request->validate([
            'professional_fee' => $amount,
            'inz_fee' => $amount,
            'advertising_fee' => $amount,
            'include_gst' => ['required', 'boolean'],
        ]);

        DB::transaction(function () use ($cases, $jobCheck, $data) {
            $case = $cases->lockForUpdate()->findOrFail($jobCheck);
            if ($case->engagements()->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['include_gst' => 'The agreement and invoice have already been issued.']);
            }
            $pricing = [
                'professional_fee_cents' => (int) round($data['professional_fee'] * 100),
                'inz_fee_cents' => (int) round($data['inz_fee'] * 100),
                'advertising_fee_cents' => (int) round($data['advertising_fee'] * 100),
                'include_gst' => (bool) $data['include_gst'],
            ];
            if ($case->engagement_pricing !== $pricing) {
                ActivityLog::record('immigration_employer.engagement_pricing_saved', [
                    'properties' => ['employer_id' => $case->employer_id, 'job_check_id' => $case->id],
                    'changes' => ['from' => $case->engagement_pricing, 'to' => $pricing],
                ]);
                $case->update(['engagement_pricing' => $pricing]);
            }
        });

        return back()->with('success', 'Employer engagement fees saved.');
    }

    public function previewEngagement(Request $request, int $jobCheck, string $document, EmployerEngagementDocuments $documents)
    {
        $job = $this->cases($this->staff($request))->with('employer')->findOrFail($jobCheck);
        $snapshot = $documents->snapshot($job, $this->engagementSettings($request));

        return response($documents->render($document, $snapshot, 'Preview'), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function issueEngagement(Request $request, int $jobCheck, EmployerEngagementDocuments $documents)
    {
        $staff = $this->staff($request);
        $documents->issue($this->cases($staff), $jobCheck, $this->engagementSettings($request), $staff);

        return back()->with('success', 'Agreement and invoice are available in the Employer Portal.');
    }

    public function emailEngagement(Request $request, int $jobCheck, EmployerEngagementDocuments $documents)
    {
        $job = $this->cases($this->staff($request))->with('employer.portalAccount')->findOrFail($jobCheck);
        $pack = $job->engagements()->firstOrFail();
        $recipient = $job->employer->portalAccount;
        if (! $recipient?->is_active || $recipient->role !== User::ROLE_EMPLOYER || ! filter_var($recipient->email, FILTER_VALIDATE_EMAIL)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['email_engagement' => 'An active Employer Portal account with a valid email is required.']);
        }
        $agreement = $documents->bytes($pack->signed_document_id ?? $pack->agreement_document_id);
        $invoice = $pack->invoice_document_id ? $documents->bytes($pack->invoice_document_id) : null;

        try {
            $sent = Mail::to($recipient->email)->send(new EmployerEngagementDocumentsMail(
                $pack->snapshot['employer_name'], $pack->invoiceNumber(), $agreement, $invoice, (bool) $pack->signed_at
            ));
        } catch (\Throwable $error) {
            report($error);
            $sent = null;
        }
        if (! $sent) {
            throw \Illuminate\Validation\ValidationException::withMessages(['email_engagement' => 'The mail service did not accept the email. The documents are available in the Employer Portal.']);
        }

        ActivityLog::record('immigration_employer.engagement_email_sent', ['properties' => [
            'employer_id' => $job->employer_id, 'engagement_id' => $pack->id, 'recipient_id' => $recipient->id,
        ]]);

        return back()->with('success', 'Engagement documents emailed to the employer.');
    }

    public function composerSearch(Request $request, string $kind)
    {
        $search = $request->validate(['search' => ['nullable', 'string', 'max:120']])['search'] ?? '';
        $staff = $this->staff($request);
        $term = '%'.$search.'%';
        $matchesEmployer = fn (Builder $query) => $query->where(fn (Builder $matches) => $matches
            ->where('legal_name', 'like', $term)->orWhere('trading_name', 'like', $term)
            ->orWhere('employer_identifier', 'like', $term));
        $employers = $this->eligibleComposerTargets($this->composerEmployers($staff), $kind)
            ->when($search !== '', $matchesEmployer)->orderBy('legal_name')->limit(30)->get(['id', 'legal_name'])
            ->map(fn (ImmigrationEmployer $employer) => ['id' => 'employer-'.$employer->id, 'employer' => $employer]);
        $jobs = $this->eligibleComposerTargets($this->composerJobs($staff), $kind)
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $matches) => $matches
                ->where('role_title', 'like', $term)->orWhereHas('employer', $matchesEmployer)))
            ->with('employer:id,legal_name')->latest('id')->limit(30)->get(['id', 'role_title', 'employer_id']);

        return response()->json(collect($employers)->concat($jobs));
    }

    public function composerDraft(Request $request, string $kind, string $targetKey)
    {
        [$targets, $targetId] = $this->composerTargetScope($this->staff($request), $targetKey);
        $target = $targets->findOrFail($targetId);
        $draft = $target->documentDrafts()->where('kind', $kind)->first();

        return response()->json([
            'draft' => $draft?->only(['settings', 'revision', 'sent_at']),
            'locked' => $this->composerLocked($target, $kind, $draft),
            'pricing' => $target instanceof ImmigrationJobCheck ? $target->engagement_pricing : null,
            'invoiceNumber' => $kind === 'invoice' ? $draft?->invoiceNumber() : null,
        ]);
    }

    public function previewComposerDocument(Request $request, string $kind, string $targetKey, EmployerEngagementDocuments $documents)
    {
        [$targets, $targetId] = $this->composerTargetScope($this->staff($request), $targetKey);
        $target = $targets->findOrFail($targetId);
        $settings = $this->composerSettings($request, $kind);
        $document = $request->validate(['document' => ['required', Rule::in(
            $kind === 'engagement' && $settings['with_invoice'] ? ['agreement', 'invoice'] : [$kind === 'engagement' ? 'agreement' : 'invoice']
        )]])['document'];
        $snapshot = $this->composerSnapshot($target, $kind, $settings, $documents);

        return response($documents->render($document, $snapshot, 'Preview'), 200, [
            'Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function saveComposerDraft(Request $request, string $kind, string $targetKey, EmployerEngagementDocuments $documents)
    {
        [$targets, $targetId] = $this->composerTargetScope($this->staff($request), $targetKey);
        $settings = $this->composerSettings($request, $kind);
        $revision = $request->validate(['revision' => ['nullable', 'ulid']])['revision'] ?? null;

        $draft = DB::transaction(function () use ($targets, $targetId, $kind, $settings, $revision, $documents) {
            $target = $targets->lockForUpdate()->findOrFail($targetId);
            $draft = $target->documentDrafts()->firstOrNew(['kind' => $kind]);
            if ($this->composerLocked($target, $kind, $draft) || $draft->revision !== $revision) {
                throw ValidationException::withMessages(['draft' => 'This draft changed or was issued. Reopen it before making further changes.']);
            }
            $draft->fill([
                'settings' => $settings, 'snapshot' => $this->composerSnapshot($target, $kind, $settings, $documents),
                'revision' => (string) Str::ulid(),
            ])->save();

            return $draft;
        });

        return response()->json([
            'revision' => $draft->revision, 'invoiceNumber' => $kind === 'invoice' ? $draft->invoiceNumber() : null,
        ]);
    }

    public function reviewComposerEmail(Request $request, string $kind, string $targetKey)
    {
        [$draft, $target, $pack, $recipient] = $this->reviewableComposerDraft($request, $kind, $targetKey);
        $attachments = $this->composerAttachments($draft);
        $jobCheck = $target instanceof ImmigrationJobCheck;
        $number = $kind === 'invoice' ? $draft->invoiceNumber() : $pack?->invoiceNumber();
        $hasAgreement = isset($attachments['agreement']);
        $hasInvoice = isset($attachments['invoice']);

        return response()->json([
            'recipient' => $recipient->email,
            'subject' => EmployerEngagementDocumentsMail::subjectFor($jobCheck, $hasAgreement, $hasInvoice, $number),
            'number_pending' => $number === null,
            'html' => view('emails.employer-engagement-documents', [
                'company' => $draft->snapshot['employer_name'],
                'number' => $number ?? '[assigned on send]',
                'jobCheck' => $jobCheck,
                'signed' => false,
                'hasAgreement' => $hasAgreement,
                'hasInvoice' => $hasInvoice,
            ])->render(),
            'attachments' => array_values($attachments),
            'documents' => collect($attachments)->map(fn (string $label, string $document) => [
                'label' => $label,
                'url' => route('portal.immigration.employers.composer.review-document', [
                    'kind' => $kind, 'targetKey' => $targetKey, 'document' => $document, 'revision' => $draft->revision,
                ], false),
            ])->values(),
            'totals' => $draft->snapshot['totals'],
            'token' => $this->composerReviewToken($draft, $recipient),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function previewComposerReviewDocument(
        Request $request, string $kind, string $targetKey, string $document, EmployerEngagementDocuments $documents
    ) {
        [$draft, , $pack] = $this->reviewableComposerDraft($request, $kind, $targetKey);
        abort_unless(isset($this->composerAttachments($draft)[$document]), 404);

        $documentId = $kind === 'invoice' ? $draft->invoice_document_id
            : ($document === 'agreement' ? $pack?->agreement_document_id : $pack?->invoice_document_id);
        $number = $kind === 'invoice' ? $draft->invoiceNumber() : ($pack?->invoiceNumber() ?? 'Assigned on send');
        $bytes = $documentId ? $documents->bytes($documentId) : $documents->render($document, $draft->snapshot, $number);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline').'; filename="Employer-'.$document.'-review.pdf"',
        ]);
    }

    private function composerAttachments(ImmigrationEmployerDocumentDraft $draft): array
    {
        if ($draft->kind === 'invoice') {
            return ['invoice' => 'Invoice'];
        }

        return ['agreement' => 'Letter of Engagement'] + ($draft->settings['with_invoice'] ? ['invoice' => 'Invoice'] : []);
    }

    private function reviewableComposerDraft(Request $request, string $kind, string $targetKey): array
    {
        [$targets, $targetId] = $this->composerTargetScope($this->staff($request), $targetKey);
        $target = $targets->findOrFail($targetId);
        $draft = $target->documentDrafts()->where('kind', $kind)->whereNull('sent_at')->firstOrFail();
        if ($request->validate(['revision' => ['required', 'ulid']])['revision'] !== $draft->revision) {
            throw ValidationException::withMessages(['draft' => 'This draft changed. Reopen it before reviewing the email.']);
        }
        $recipient = $this->composerRecipient($target);
        $pack = $kind === 'engagement' ? $target->engagements()->first() : null;
        if ($pack && ($pack->snapshot != $draft->snapshot
            || (bool) $pack->invoice_document_id !== (bool) $draft->settings['with_invoice'])) {
            throw ValidationException::withMessages(['draft' => 'An engagement was already issued for this selection.']);
        }

        return [$draft, $target, $pack, $recipient];
    }

    public function sendComposerEmail(Request $request, string $kind, string $targetKey, EmployerEngagementDocuments $documents)
    {
        $staff = $this->staff($request);
        [$targets, $targetId] = $this->composerTargetScope($staff, $targetKey);
        $token = $request->validate(['token' => ['required', 'string', 'size:64']])['token'];

        // Commit issuance independently so a mail error leaves the same PDFs available for retry.
        DB::transaction(function () use ($targets, $targetId, $kind, $token, $staff, $documents) {
            $target = (clone $targets)->lockForUpdate()->findOrFail($targetId);
            $draft = $target->documentDrafts()->where('kind', $kind)->firstOrFail();
            $recipient = $this->composerRecipient($target);
            $this->requireComposerReview($draft, $recipient, $token);
            if ($draft->sent_at) {
                return;
            }

            if ($kind === 'engagement') {
                $pack = $target->engagements()->first();
                if (! $pack) {
                    // Ensure the adviser is still licensed when a new agreement is issued.
                    $documents->snapshot($target, $draft->settings, $draft->snapshot['pricing']);
                }
                $documents->issue(clone $targets, $targetId, $draft->settings, $staff, $draft->snapshot, $draft->settings['with_invoice']);
            } elseif (! $draft->invoice_document_id) {
                $documents->issueStandaloneInvoice($target, $draft, $staff);
            }
        });

        DB::transaction(function () use ($targets, $targetId, $kind, $token, $documents) {
            $target = $targets->lockForUpdate()->findOrFail($targetId);
            $draft = $target->documentDrafts()->where('kind', $kind)->firstOrFail();
            $recipient = $this->composerRecipient($target);
            $this->requireComposerReview($draft, $recipient, $token);
            if ($draft->sent_at) {
                return;
            }

            $pack = $kind === 'engagement' ? $target->engagements()->firstOrFail() : null;
            $agreement = $pack ? $documents->bytes($pack->agreement_document_id) : null;
            $invoiceId = $pack ? $pack->invoice_document_id : $draft->invoice_document_id;
            $invoice = $invoiceId ? $documents->bytes($invoiceId) : null;
            try {
                $sent = Mail::to($recipient->email)->send(new EmployerEngagementDocumentsMail(
                    $draft->snapshot['employer_name'], $pack?->invoiceNumber() ?? $draft->invoiceNumber(), $agreement, $invoice, jobCheck: $target instanceof ImmigrationJobCheck,
                ));
            } catch (\Throwable $error) {
                report($error);
                $sent = null;
            }
            if (! $sent) {
                throw ValidationException::withMessages(['email' => 'The mail service did not accept the message. Reopen the draft to review and retry.']);
            }
            $draft->update(['sent_at' => now()]);
            ActivityLog::record('immigration_employer.composer_email_sent', ['properties' => [
                'draft_id' => $draft->id, 'job_check_id' => $target instanceof ImmigrationJobCheck ? $target->id : null, 'recipient_id' => $recipient->id,
            ]]);
        });

        return response()->json(['message' => 'Documents emailed to the employer.']);
    }

    private function eligibleComposerTargets(Builder $targets, string $kind): Builder
    {
        return $targets->whereDoesntHave('documentDrafts', fn (Builder $draft) => $draft->where('kind', $kind)->whereNotNull('sent_at'))
            ->when($kind === 'engagement', fn (Builder $targets) => $targets->where(fn (Builder $query) => $query->doesntHave('engagements')
                ->orWhereHas('documentDrafts', fn (Builder $draft) => $draft->where('kind', 'engagement')->whereNull('sent_at'))));
    }

    private function composerTargetScope(User $staff, string $key): array
    {
        if (str_starts_with($key, 'employer-')) {
            return [$this->composerEmployers($staff), (int) substr($key, strlen('employer-'))];
        }

        return [$this->composerJobs($staff)->with('employer.portalAccount'), (int) $key];
    }

    private function composerEmployers(User $staff): Builder
    {
        return $this->documentEmployers($staff)->whereNull('archived_at');
    }

    private function documentEmployers(User $staff): Builder
    {
        return ImmigrationEmployer::query()->when(! $this->canManage($staff), fn (Builder $query) => $query
            ->where(fn (Builder $company) => $company->where('referred_to', $staff->id)
                ->orWhereHas('jobChecks', fn (Builder $job) => $job->where('assigned_to', $staff->id))));
    }

    private function composerJobs(User $staff): Builder
    {
        return $this->cases($staff)->whereHas('employer', fn (Builder $employer) => $employer->whereNull('archived_at'));
    }

    private function composerLocked(ImmigrationJobCheck|ImmigrationEmployer $target, string $kind, ?ImmigrationEmployerDocumentDraft $draft): bool
    {
        return $draft?->sent_at || $draft?->invoice_document_id || ($kind === 'engagement' && $target->engagements()->exists());
    }

    private function composerSettings(Request $request, string $kind): array
    {
        $amount = ['required', 'numeric', 'between:0,9999999', 'decimal:0,2'];

        return $request->validate([
            'issued_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:issued_date'],
            'include_gst' => ['required', 'boolean'],
            ...($kind === 'engagement' ? [
                'adviser_id' => ['required', 'integer', Rule::exists('users', 'id')->whereNull('deleted_at')],
                'professional_fee' => $amount, 'inz_fee' => $amount, 'advertising_fee' => $amount,
                'with_invoice' => ['required', 'boolean'],
            ] : [
                'items' => ['required', 'array', 'min:1', 'max:25'],
                'items.*' => ['required', 'array:description,quantity,unit_price,taxable'],
                'items.*.description' => ['required', 'string', 'max:255'],
                'items.*.quantity' => ['required', 'integer', 'between:1,1000'],
                'items.*.unit_price' => $amount,
                'items.*.taxable' => ['required', 'boolean'],
            ]),
        ]);
    }

    private function composerSnapshot(ImmigrationJobCheck|ImmigrationEmployer $target, string $kind, array $settings, EmployerEngagementDocuments $documents): array
    {
        if ($kind === 'engagement') {
            $pricing = [
                'professional_fee_cents' => (int) round($settings['professional_fee'] * 100),
                'inz_fee_cents' => (int) round($settings['inz_fee'] * 100),
                'advertising_fee_cents' => (int) round($settings['advertising_fee'] * 100),
                'include_gst' => (bool) $settings['include_gst'],
            ];

            return $documents->snapshot($target, $settings, $pricing);
        }

        $job = $target instanceof ImmigrationJobCheck ? $target : null;
        $items = array_map(fn (array $item) => [
            'description' => $item['description'], 'quantity' => (int) $item['quantity'],
            'unit_cents' => (int) round($item['unit_price'] * 100), 'taxable' => (bool) $item['taxable'],
        ], $settings['items']);
        $subtotal = $taxable = 0;
        foreach ($items as $item) {
            $amount = $item['quantity'] * $item['unit_cents'];
            $subtotal += $amount;
            $taxable += $item['taxable'] ? $amount : 0;
        }
        $gst = $settings['include_gst'] ? (int) round($taxable * VisaType::GST_RATE) : 0;

        return [
            'employer_name' => ($job?->employer ?? $target)->legal_name, 'role_title' => $job?->role_title,
            'issued_date' => $settings['issued_date'], 'due_date' => $settings['due_date'], 'items' => $items,
            'totals' => ['subtotal_cents' => $subtotal, 'gst_cents' => $gst, 'total_cents' => $subtotal + $gst],
            'company' => \App\Services\Immigration\InvoiceGenerator::COMPANY,
            'bank' => \App\Services\Immigration\InvoiceGenerator::BANK,
        ];
    }

    private function composerRecipient(ImmigrationJobCheck|ImmigrationEmployer $target): User
    {
        $company = $target instanceof ImmigrationJobCheck ? $target->employer : $target;
        $recipient = $company->portalAccount;
        if (! $recipient?->is_active || $recipient->role !== User::ROLE_EMPLOYER || ! filter_var($recipient->email, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['email' => 'An active Employer Portal account with a valid email is required.']);
        }

        return $recipient;
    }

    private function composerReviewToken(ImmigrationEmployerDocumentDraft $draft, User $recipient): string
    {
        return hash_hmac('sha256', json_encode([$draft->revision, $recipient->id, $recipient->email], JSON_THROW_ON_ERROR), config('app.key'));
    }

    private function requireComposerReview(ImmigrationEmployerDocumentDraft $draft, User $recipient, string $token): void
    {
        if (! hash_equals($this->composerReviewToken($draft, $recipient), $token)) {
            throw ValidationException::withMessages(['review' => 'The draft or recipient changed. Review the email again before sending.']);
        }
    }

    private function engagementSettings(Request $request): array
    {
        return $request->validate([
            'adviser_id' => ['required', 'integer', Rule::exists('users', 'id')->whereNull('deleted_at')],
            'issued_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:issued_date'],
        ]);
    }

    private function staff(Request $request): User
    {
        $user = $request->user();
        abort_unless($user->is_active && ($user->isAdmin() || in_array($user->role, self::STAFF_ROLES, true)), 403);

        return $user;
    }

    private function canManage(User $user): bool
    {
        return $user->isAdmin() || $user->isImmigrationManager();
    }

    private function cases(User $user): Builder
    {
        return ImmigrationJobCheck::query()
            ->when(! $this->canManage($user), fn (Builder $query) => $query->where('assigned_to', $user->id));
    }

    private function employers(User $user): Builder
    {
        return ImmigrationEmployer::query()->when(! $this->canManage($user), fn (Builder $query) => $query
            ->whereIn('id', $this->cases($user)->select('employer_id')));
    }

    private function documents(User $user): Builder
    {
        return ImmigrationEmployerDocument::query()
            ->where(function (Builder $documents) use ($user) {
                $documents->whereIn('job_check_id', $this->cases($user)->select('id'))
                    ->orWhere(fn (Builder $companyFiles) => $companyFiles->whereNull('job_check_id')
                        ->where(fn (Builder $visible) => $visible->where('category', 'accreditation')
                            ->orWhereIn('employer_id', $this->documentEmployers($user)->select('id'))));
            });
    }

    private function assignableStaff(): Builder
    {
        return User::query()->where('is_active', true)
            ->whereIn('role', self::ASSIGNEE_ROLES);
    }

    private function caseRules(User $user, bool $creating): array
    {
        $assignment = $this->canManage($user)
            ? ['sometimes', 'nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)
                ->whereIn('role', self::ASSIGNEE_ROLES)->whereNull('deleted_at')]
            : ['prohibited'];

        if ($creating) {
            return [
                'employer_id' => ['required', 'integer'],
                'role_title' => ['required', 'string', 'max:255'],
                'assigned_to' => $assignment,
            ];
        }

        return [
            'employer_id' => ['prohibited'],
            'role_title' => ['required', 'string', 'max:255'],
            'stage' => ['required', Rule::in(array_keys(ImmigrationJobCheck::STAGES))],
            'assigned_to' => $assignment,
            'details' => ['present', 'array:occupation_code,positions,work_location,guaranteed_hours,maximum_hours,wage_min,wage_max,job_requirements,engagement_status,invoice_status,inz1279_status,ad_url,ad_starts_on,ad_closes_on,inz_reference,lodged_on,decision_on,token_expires_on,notes'],
            'details.occupation_code' => ['nullable', 'string', 'max:32'],
            'details.positions' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'details.work_location' => ['nullable', 'string', 'max:255'],
            'details.guaranteed_hours' => ['nullable', 'required_with:details.maximum_hours', 'numeric', 'between:0,168'],
            'details.maximum_hours' => ['nullable', 'numeric', 'between:0,168', 'gte:details.guaranteed_hours'],
            'details.wage_min' => ['nullable', 'required_with:details.wage_max', 'numeric', 'between:0,1000000'],
            'details.wage_max' => ['nullable', 'numeric', 'between:0,1000000', 'gte:details.wage_min'],
            'details.job_requirements' => ['nullable', 'string', 'max:5000'],
            'details.engagement_status' => ['nullable', Rule::in(['sent', 'signed'])],
            'details.invoice_status' => ['nullable', Rule::in(['unpaid', 'paid'])],
            'details.inz1279_status' => ['nullable', Rule::in(['requested', 'received', 'verified'])],
            'details.ad_url' => ['nullable', 'url:http,https', 'max:2048'],
            'details.ad_starts_on' => ['nullable', 'required_with:details.ad_closes_on', 'date_format:Y-m-d'],
            'details.ad_closes_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:details.ad_starts_on'],
            'details.inz_reference' => ['nullable', 'string', 'max:128'],
            'details.lodged_on' => ['nullable', 'date_format:Y-m-d'],
            'details.decision_on' => ['nullable', 'date_format:Y-m-d'],
            'details.token_expires_on' => ['nullable', 'date_format:Y-m-d'],
            'details.notes' => ['nullable', 'string', 'max:10000'],
        ];
    }
}
