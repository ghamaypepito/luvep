<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\ImmigrationEmployer;
use App\Models\ImmigrationEmployerDocument;
use App\Models\ImmigrationJobCheck;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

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
        $search = $request->validate(['search' => ['nullable', 'string', 'max:120']])['search'] ?? '';
        $profile = $employer === null ? null : (clone $query)->withExists('portalAccount')->findOrFail($employer);
        $cases = ImmigrationJobCheck::query();

        return inertia('portal/immigration/EmployerDirectory', [
            'employer' => $profile,
            'employers' => $profile ? null : $query
                ->select('id', 'legal_name', 'trading_name', 'employer_identifier', 'stage', 'accreditation_expires_on', 'updated_at', 'contact_email', 'portal_requested_at')
                ->withExists('portalAccount')
                ->selectSub($cases->selectRaw('count(*)')->whereColumn('employer_id', 'immigration_employers.id'), 'job_checks_count')
                ->selectSub(ImmigrationEmployerDocument::query()->selectRaw('count(*)')->where('category', 'accreditation')
                    ->whereNull('job_check_id')->whereColumn('employer_id', 'immigration_employers.id'), 'accreditation_document_count')
                ->when($search !== '', fn (Builder $employers) => $employers->where(function (Builder $matches) use ($search) {
                    $term = '%'.$search.'%';
                    $matches->where('legal_name', 'like', $term)
                        ->orWhere('trading_name', 'like', $term)
                        ->orWhere('employer_identifier', 'like', $term);
                }))
                ->orderBy('legal_name')->orderBy('id')->paginate(25)->withQueryString(),
            'jobChecks' => $profile ? ImmigrationJobCheck::where('employer_id', $profile->id)
                ->select('id', 'role_title', 'stage', 'assigned_to')->with('assignee:id,name')
                ->latest('id')->paginate(25) : null,
            'documents' => $profile ? $this->documents($user)->where('employer_id', $profile->id)
                ->whereNull('job_check_id')->latest('id')->get() : [],
            'search' => $search,
            'canManage' => $canManage,
            'employerStages' => ImmigrationEmployer::STAGES,
            'jobStages' => ImmigrationJobCheck::STAGES,
            'categories' => ImmigrationEmployerDocument::CATEGORIES,
        ]);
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
                $employer->touch();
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
        $case = null;
        if ($request->route('jobCheck') !== null) {
            $case = ImmigrationJobCheck::with(['employer', 'assignee:id,name'])->findOrFail($request->route('jobCheck'));
        }

        $canManage = $this->canManage($user);
        $search = $request->validate(['search' => ['nullable', 'string', 'max:120']])['search'] ?? '';

        return inertia('portal/immigration/EmployerJobChecks', [
            'jobCheck' => $case,
            'cases' => $case ? null : ImmigrationJobCheck::query()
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
            'employers' => $case ? [] : $this->employers($user)->orderBy('legal_name')->get(['id', 'legal_name']),
            'staff' => $canManage ? $this->assignableStaff()->orderBy('name')->get(['id', 'name']) : [],
            'canManage' => $canManage,
            'canEditJobCheck' => $case && ($canManage || (int) $case->assigned_to === $user->id),
            'engagementTotals' => $case?->engagementTotals(),
            'stages' => ImmigrationJobCheck::STAGES,
            'search' => $search,
            'documents' => $case ? $this->documents($user)->where('job_check_id', $case->id)->latest('id')->get() : [],
            'documentCategories' => array_diff_key(ImmigrationEmployerDocument::CATEGORIES, ['accreditation' => true]),
            'employerStages' => ImmigrationEmployer::STAGES,
        ]);
    }

    public function storeEmployer(Request $request)
    {
        $user = $this->staff($request);
        abort_unless($this->canManage($user), 403);

        ImmigrationEmployer::create($request->validate($this->employerRules()));

        return back()->with('success', 'Employer added.');
    }

    public function updateEmployer(Request $request, int $employer)
    {
        abort_unless($this->canManage($this->staff($request)), 403);
        $record = ImmigrationEmployer::findOrFail($employer);
        $data = $request->validate($this->employerRules($record));
        DB::transaction(function () use ($employer, $data) {
            $record = ImmigrationEmployer::lockForUpdate()->findOrFail($employer);
            $record->fill($data);
            if ($record->isDirty('stage')) {
                ActivityLog::record('immigration_employer.stage_changed', [
                    'properties' => ['employer_id' => $record->id],
                    'changes' => ['stage' => ['from' => $record->getOriginal('stage'), 'to' => $record->stage]],
                ]);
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
            'stage' => ['nullable', Rule::in(array_keys(ImmigrationEmployer::STAGES))],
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
            $case->fill([
                'role_title' => $data['role_title'],
                'stage' => $data['stage'],
                'details' => array_replace($case->details, $data['details']),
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
                $documents->whereNull('job_check_id')->orWhereIn('job_check_id', $this->cases($user)->select('id'));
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
