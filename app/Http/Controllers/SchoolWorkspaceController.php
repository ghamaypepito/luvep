<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Lead;
use App\Models\Program;
use App\Models\School;
use App\Models\SchoolWorkspaceFile;
use App\Models\SchoolWorkspaceRecord;
use App\Services\CommunicationService;
use App\Services\SchoolWorkspaceData;
use App\Support\LeadAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SchoolWorkspaceController extends Controller
{
    public const STATUSES = SchoolWorkspaceRecord::STATUSES;

    private function authorizeStaff(Request $request): void
    {
        abort_unless(self::canManage($request), 403);
        abort_unless(SchoolWorkspaceRecord::available(), 503, 'School management is being installed. Existing school information and Programs remain available. Please retry shortly.');
    }

    public static function canManage(Request $request): bool
    {
        $user = $request->user();

        return $user?->is_active && ($user->isAdmin() || $user->role === 'education')
            && ! $request->attributes->has('user_view_actor');
    }

    public function studentEnrolments(Lead $lead): array
    {
        $records = SchoolWorkspaceRecord::where('kind', 'enrolment')->where('lead_id', $lead->id)
            ->with(['school:id,name', 'program:id,title'])
            ->latest('id')->get()
            ->sortBy(fn ($record) => in_array(data_get($record->data, 'status'), ['Enrolled', 'Currently Studying'], true) ? 0 : 1)
            ->values()
            ->map(fn (SchoolWorkspaceRecord $record) => [
                'id' => $record->id, 'version' => $record->version,
                'school_id' => $record->school_id, 'school' => $record->school?->name,
                'program_id' => $record->program_id, 'program' => $record->program?->title,
                ...Arr::only($record->data ?? [], ['status', 'intake', 'starts_on', 'ends_on']),
            ]);
        $plan = $lead->studyPlans->first();

        return [
            'records' => $records,
            'schools' => School::orderBy('name')->get(['id', 'name'])->map(fn (School $school) => $school->only('id', 'name')),
            'programs' => Program::whereNotNull('school_id')->orderBy('title')->get(['id', 'school_id', 'title']),
            'statuses' => self::STATUSES['enrolment'],
            'plan' => [
                'program' => $plan?->preferred_course,
                'school_id' => $lead->school_id,
                'school' => $lead->school?->name ?: ($lead->student_school ?: implode(' · ', array_unique(array_filter($plan?->program_schools ?? [])))),
                'intake' => $plan?->preferred_intake,
                'starts_on' => data_get($lead->education_notes, 'actual_course_started_on'),
            ],
        ];
    }

    public function saveStudentEnrolment(Request $request, int $leadId, ?int $recordId = null)
    {
        $this->authorizeStaff($request);
        $lead = Lead::where(fn ($query) => $query->where('is_student', true)->orWhereNotNull('education_stage'))->findOrFail($leadId);
        abort_unless(LeadAccess::canView($request->user(), $lead), 403);
        $data = $request->validate([
            'school_id' => ['required', 'integer', Rule::exists('schools', 'id')],
            'program_id' => ['required', 'integer', Rule::exists('programs', 'id')->where('school_id', $request->integer('school_id'))],
            'version' => [$recordId ? 'required' : 'nullable', 'integer', 'min:1'],
        ] + $this->enrolmentFields());
        $this->validateDateOrder($data, 'starts_on', 'ends_on');

        DB::transaction(function () use ($request, $lead, $recordId, $data) {
            School::whereKey($data['school_id'])->lockForUpdate()->firstOrFail();
            Program::where('school_id', $data['school_id'])->whereKey($data['program_id'])->lockForUpdate()->firstOrFail();
            $record = $recordId
                ? SchoolWorkspaceRecord::where('lead_id', $lead->id)->where('kind', 'enrolment')->lockForUpdate()->findOrFail($recordId)
                : new SchoolWorkspaceRecord(['kind' => 'enrolment', 'lead_id' => $lead->id, 'created_by' => $request->user()->id, 'version' => 0]);
            if ($recordId && $record->version !== (int) $data['version']) {
                throw ValidationException::withMessages(['record' => 'This enrolment changed. Refresh before editing again.']);
            }
            $this->validateUniqueEnrolment($data['school_id'], $data['program_id'], $lead->id, $data['intake'], $recordId);
            $record->fill([
                'school_id' => $data['school_id'], 'program_id' => $data['program_id'],
                'data' => array_replace($record->data ?? [], Arr::only($data, array_keys($this->enrolmentFields()))),
                'updated_by' => $request->user()->id, 'version' => $record->version + 1,
            ])->save();
            ActivityLog::record('school.workspace_saved', ['properties' => [
                'school_id' => (int) $record->school_id, 'record_id' => $record->id, 'kind' => 'enrolment', 'version' => $record->version,
            ]]);
        });

        return back()->with('success', 'School enrolment saved.');
    }

    private function enrolmentFields(): array
    {
        return [
            'status' => ['required', Rule::in(self::STATUSES['enrolment'])],
            'intake' => 'required|string|max:120',
            'starts_on' => 'nullable|date_format:Y-m-d',
            'ends_on' => 'nullable|date_format:Y-m-d',
        ];
    }

    private function validateDateOrder(array $data, string $start, string $end): void
    {
        if (filled($data[$start] ?? null) && filled($data[$end] ?? null) && $data[$end] < $data[$start]) {
            throw ValidationException::withMessages([$end => 'The end date must be on or after the start date.']);
        }
    }

    private function validateUniqueEnrolment($schoolId, $programId, $leadId, $intake, $recordId): void
    {
        if (SchoolWorkspaceRecord::where('school_id', $schoolId)->where('kind', 'enrolment')
            ->where('program_id', $programId)->where('lead_id', $leadId)->where('data->intake', $intake)
            ->when($recordId, fn ($query) => $query->where('id', '!=', $recordId))->exists()) {
            throw ValidationException::withMessages(['record' => 'This student already has an enrolment for this programme and intake. Edit the existing record.']);
        }
    }

    public function show(Request $request, $id)
    {
        $this->authorizeStaff($request);
        $school = School::findOrFail($id);

        return inertia('portal/education/SchoolWorkspace', SchoolWorkspaceData::forSchool($request, $school));
    }

    public function storeNote(Request $request, $id)
    {
        $this->authorizeStaff($request);
        $school = School::findOrFail($id);
        $validated = $request->validate(['body' => 'required|string|max:5000']);
        $author = $request->user();

        SchoolWorkspaceRecord::create([
            'school_id' => $school->id,
            'kind' => SchoolWorkspaceRecord::KIND_NOTE,
            'data' => ['body' => $validated['body'], 'author' => $author->name],
            'created_by' => $author->id,
            'updated_by' => $author->id,
        ]);

        return back();
    }

    public function sendEmail(Request $request, $id, CommunicationService $comms)
    {
        $this->authorizeStaff($request);
        $school = School::findOrFail($id);
        $data = $request->validate([
            'to' => 'required|email|max:191',
            'cc' => 'nullable|array|max:10',
            'cc.*' => 'email|max:191',
            'subject' => 'required|string|max:255|not_regex:/[\r\n]/',
            'body' => 'nullable|string|max:100000',
            'attachments' => 'nullable|array|max:5',
            'attachments.*' => 'file|mimes:pdf,doc,docx,xls,xlsx,csv,txt,jpg,jpeg,png,eml,msg|max:10240',
        ]);
        $body = $data['body'] ?? '';
        $summary = trim(html_entity_decode(strip_tags(preg_replace('~</(?:p|div|li)>|<br\s*/?>~i', "\n", $body)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($summary === '' && empty($data['attachments'])) {
            throw ValidationException::withMessages(['body' => 'Write a message or attach a file first.']);
        }
        $paths = [];
        try {
            foreach ($request->file('attachments', []) as $file) {
                $path = $file->store('school-workspace/'.$id, 'local');
                if (! $path) {
                    throw ValidationException::withMessages(['attachments' => 'The attachment could not be stored. Please try again.']);
                }
                $paths[] = ['name' => mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 200), 'path' => $path];
            }
            DB::transaction(function () use ($school, $request, $data, $comms, $body, $summary, $paths) {
                $current = School::whereKey($school->id)->lockForUpdate()->firstOrFail();
                $to = strtolower($data['to']);
                $contact = collect(SchoolWorkspaceData::emailContacts($current))->firstWhere('email', $to);
                if (! $contact) {
                    throw ValidationException::withMessages(['to' => 'Choose a current email contact for this school.']);
                }
                $cc = array_values(array_diff(array_unique(array_map('strtolower', $data['cc'] ?? [])), [$to]));
                $log = $comms->sendComposedEmail($to, $data['subject'], $body, $paths,
                    cc: implode(', ', $cc), afterCommit: true, schoolId: $school->id);
                $record = SchoolWorkspaceRecord::create(['school_id' => $school->id, 'kind' => 'communication',
                    'created_by' => $request->user()->id, 'updated_by' => $request->user()->id, 'version' => 1,
                    'data' => ['type' => 'Email', 'status' => 'Awaiting Response', 'subject' => $data['subject'],
                        'communicated_on' => now('Pacific/Auckland')->toDateString(), 'staff_id' => $request->user()->id,
                        'contact' => $contact['name'] ?: $to, 'summary' => $summary, 'to' => $to, 'cc' => $cc,
                        'message_log_id' => $log->id],
                ]);
                $record->files()->createMany($paths);
                ActivityLog::record('school.workspace_saved', ['properties' => ['school_id' => $school->id,
                    'record_id' => $record->id, 'kind' => 'communication', 'version' => 1]]);
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete(array_column($paths, 'path'));
            throw $e;
        }

        return back()->with('success', 'School email queued.');
    }

    public function save(Request $request, $id, $kind, $recordId = null)
    {
        $this->authorizeStaff($request);
        School::findOrFail($id);
        abort_unless(in_array($kind, ['enrolment', 'communication', 'intake', 'course'], true), 404);
        if ($recordId) {
            SchoolWorkspaceRecord::where('school_id', $id)->where('kind', $kind)->findOrFail($recordId);
        }
        $rules = [
            'version' => [$recordId ? 'required' : 'nullable', 'integer', 'min:1'],
            'program_id' => [$kind === 'communication' ? 'prohibited' : 'required', 'nullable', 'integer', Rule::exists('programs', 'id')->where('school_id', $id)],
            'lead_id' => [$kind === 'enrolment' ? 'required' : 'prohibited', 'nullable', 'integer', Rule::exists('leads', 'id')->where(fn ($q) => $q->whereIn('id', Lead::inStudentsRegister()->select('id')))],
            'attachments' => 'nullable|array|max:5',
            'attachments.*' => 'file|mimes:pdf,doc,docx,xls,xlsx,csv,txt,jpg,jpeg,png,eml,msg|max:10240',
        ];
        $fields = match ($kind) {
            'enrolment' => $this->enrolmentFields(),
            'communication' => ['status' => ['required', Rule::in(self::STATUSES[$kind])], 'communicated_on' => 'required|date_format:Y-m-d',
                'subject' => 'required|string|max:255', 'type' => 'required|in:Email,Meeting,Phone Call,Other', 'contact' => 'nullable|string|max:191',
                'staff_id' => ['required', 'integer', Rule::exists('users', 'id')->where('is_active', true)->whereIn('role', ['admin', 'super_admin', 'education'])],
                'summary' => 'required|string|max:10000', 'follow_up' => 'nullable|string|max:2000', 'follow_up_on' => 'nullable|date_format:Y-m-d'],
            'intake' => ['status' => ['required', Rule::in(self::STATUSES[$kind])], 'name' => 'required|string|max:191',
                'opens_on' => 'nullable|date_format:Y-m-d', 'closes_on' => 'nullable|date_format:Y-m-d',
                'starts_on' => 'required|date_format:Y-m-d', 'ends_on' => 'nullable|date_format:Y-m-d', 'campus' => 'nullable|string|max:191'],
            'course' => ['application_fee' => 'nullable|numeric|min:0|max:99999999.99|decimal:0,2',
                'other_fees' => 'nullable|string|max:3000', 'currency' => 'required|string|regex:/^[A-Z]{3}$/',
                'status' => 'required|in:Active,Inactive,Archived'],
        };
        $validated = $request->validate($rules + $fields);
        foreach ([['starts_on', 'ends_on'], ['opens_on', 'closes_on']] as [$start, $end]) {
            $this->validateDateOrder($validated, $start, $end);
        }
        $paths = [];
        try {
            foreach ($request->file('attachments', []) as $file) {
                $path = $file->store('school-workspace/'.$id, 'local');
                if (! $path) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['attachments' => 'The attachment could not be stored. Please try again.']);
                }
                $paths[] = ['name' => mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 200),
                    'path' => $path];
            }
            DB::transaction(function () use ($request, $id, $kind, $recordId, $validated, $fields, $paths) {
                School::whereKey($id)->lockForUpdate()->firstOrFail();
                if (isset($validated['program_id'])) {
                    Program::where('school_id', $id)->whereKey($validated['program_id'])->lockForUpdate()->firstOrFail();
                }
                $record = $recordId ? SchoolWorkspaceRecord::where('school_id', $id)->where('kind', $kind)->lockForUpdate()->findOrFail($recordId)
                    : new SchoolWorkspaceRecord(['school_id' => $id, 'kind' => $kind, 'created_by' => $request->user()->id, 'version' => 0]);
                if ($recordId && $record->version !== (int) $validated['version']) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['record' => 'This record changed. Refresh before editing again.']);
                }
                // One school-course supplement; existing Programs remains authoritative for catalogue prices/details.
                if ($kind === 'course') {
                    if (SchoolWorkspaceRecord::where('school_id', $id)->where('kind', 'course')->where('program_id', $validated['program_id'])
                        ->when($recordId, fn ($q) => $q->where('id', '!=', $recordId))->exists()) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['record' => 'This course already has school details. Edit that record.']);
                    }
                }
                if ($kind === 'enrolment') {
                    $this->validateUniqueEnrolment($id, $validated['program_id'], $validated['lead_id'], $validated['intake'], $recordId);
                }
                $retained = array_intersect_key($record->data ?? [], array_flip(['message_log_id', 'to', 'cc']));
                $record->fill(['program_id' => $validated['program_id'] ?? null, 'lead_id' => $validated['lead_id'] ?? null,
                    'data' => array_intersect_key($validated, $fields) + $retained, 'updated_by' => $request->user()->id, 'version' => $record->version + 1])->save();
                foreach ($paths as $path) {
                    $record->files()->create($path);
                }
                ActivityLog::record('school.workspace_saved', ['properties' => ['school_id' => (int) $id, 'record_id' => $record->id, 'kind' => $kind, 'version' => $record->version]]);
            });
        } catch (\Throwable $e) {
            foreach ($paths as $path) {
                Storage::disk('local')->delete($path['path']);
            }
            throw $e;
        }

        return back()->with('success', 'School record saved.');
    }

    public function download(Request $request, $id, $recordId, $fileId)
    {
        $this->authorizeStaff($request);
        School::findOrFail($id);
        $record = SchoolWorkspaceRecord::where('school_id', $id)->findOrFail($recordId);
        $file = SchoolWorkspaceFile::where('school_workspace_record_id', $record->id)->findOrFail($fileId);
        abort_unless(Storage::disk('local')->exists($file->path), 404);

        return Storage::disk('local')->download($file->path, $file->name, ['X-Content-Type-Options' => 'nosniff']);
    }
}
