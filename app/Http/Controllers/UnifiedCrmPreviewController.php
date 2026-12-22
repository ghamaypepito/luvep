<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\LeadTask;
use App\Models\Program;
use App\Models\ActivityLog;
use App\Models\Setting;
use App\Support\CaseRecordAccess;
use App\Services\Ghl\UnifiedCrmConnection;
use App\Services\EducationImmigrationHandoff;
use App\Services\UnifiedCrmLeadActivity;
use App\Services\UnifiedCrmGmail;
use App\Services\UnifiedCrmViews;
use App\Services\SalesCrmEmailAccess;
use App\Services\Ghl\GhlConnection;
use App\Services\Ghl\CrmEmailSignature;
use App\Services\Ghl\UnifiedCrmInbox;
use App\Services\Ghl\UnifiedCrmEmail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class UnifiedCrmPreviewController extends Controller
{
    private const TABLE = 'unified_crm_preview_state';

    private const ACCOMMODATION_STAGES = ['Accommodation client', 'Viewing', 'Agreement', 'Moved in'];

    private const PORTALS = [
        ['is_student', 'student', 'education_stage', 'education'],
        ['is_immigration_case', 'immigration', 'immigration_stage', 'immigration'],
        ['is_english_student', 'english', 'english_stage', 'english'],
        ['is_accommodation_client', 'accommodation', null, 'accommodation'],
    ];

    private const PROPERTIES = [
        'email' => 'email',
        'phone' => 'phone',
        'whatsapp' => 'whatsapp',
        'country' => 'residence_country',
    ];

    private const SERVICE_FIELDS = [
        ['school' => 'student_school', 'course' => 'preferred_course', 'intake' => 'preferred_intake'],
        ['visa' => 'inz_visa_type', 'priority' => 'immigration_priority', 'lodged' => 'inz_lodged_at'],
        ['test' => 'english_test_type', 'score' => 'english_test_overall_score'],
        [],
    ];

    private function guard(Request $request): void
    {
        abort_unless(\App\Support\UnifiedCrmAccess::enabled(), 404);
        abort_unless(\App\Support\CaseRecordAccess::canManage($request), 403);
    }

    private function stages(): array
    {
        return [Lead::EDUCATION_STAGES, Lead::IMMIGRATION_STAGES, Lead::ENGLISH_STAGES, self::ACCOMMODATION_STAGES];
    }

    private function project(Lead $lead, int $accommodationStage = 0): array
    {
        $work = [];
        $serviceDefaults = [];
        $immigrationHandoff = in_array($lead->education_stage, Lead::EDUCATION_STAGES_IMMIGRATION, true);
        $stages = $this->stages();
        foreach (self::PORTALS as $index => [$flag, , $column]) {
            $found = $column ? array_search($lead->$column, $stages[$index], true) : false;
            $serviceDefaults[$index] = $index === 3 ? $accommodationStage : ($found === false ? 0 : $found);
            if ($lead->$flag || ($index === 1 && $immigrationHandoff)) {
                $work[$index] = $serviceDefaults[$index];
            }
        }

        $details = collect(self::PROPERTIES)->map(fn ($column) => (string) $lead->$column)->all();
        $details['affiliate'] = $lead->agent?->name ?? '';
        $data = [];
        foreach (self::SERVICE_FIELDS as $index => $columns) {
            foreach ($columns as $key => $column) {
                $value = (string) $lead->$column;
                $data[$index][$key] = in_array($key, ['intake', 'lodged'], true) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value)
                    ? substr($value, 0, 10) : $value;
            }
        }

        return [
            'dbId' => $lead->id,
            'leadCode' => $lead->lead_id,
            'avatarUrl' => $lead->crmAvatar
                ? route('portal.unified-crm.avatar', [$lead->id, $lead->crmAvatar->id], false) : null,
            'name' => trim(implode(' ', array_filter([$lead->first_name, $lead->middle_name, $lead->last_name]))),
            'stage' => match (true) {
                $work !== [] => 'Client',
                $lead->stage === 'Not Qualified' => 'Not a fit',
                in_array($lead->stage, ['Consultation Done', 'Proposal Sent', 'Program Selected'], true) => 'Qualified',
                in_array($lead->stage, ['Contact Attempted', 'Contacted for Booking', 'Booking Confirmation', 'Missed the Meeting'], true) => 'Follow up',
                default => 'New lead',
            },
            'details' => $details,
            'source' => $lead->source,
            'work' => (object) $work,
            'serviceDefaults' => (object) $serviceDefaults,
            'requiredServices' => $immigrationHandoff ? ['1'] : [],
            'portalData' => (object) $data,
            'educationProgram' => $lead->educationPathwayProgram ? $this->programOption($lead->educationPathwayProgram) : null,
            'hasSelectedEducationProgram' => (bool) $lead->preferred_program_id,
            'version' => hash('sha256', json_encode($lead->getAttributes(), JSON_THROW_ON_ERROR)),
        ];
    }

    private function programOption(Program $program): array
    {
        return ['id' => $program->id, 'title' => $program->title, 'school' => $program->institution];
    }

    public function educationPrograms(Request $request): JsonResponse
    {
        $this->guard($request);
        $input = $request->validate(['q' => 'nullable|string|max:100']);
        $search = trim($input['q'] ?? '');
        $query = Program::query()->where('status', 'published');
        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(fn ($query) => $query->whereRaw('LOWER(title) LIKE ?', [$like])
                ->orWhereRaw('LOWER(institution) LIKE ?', [$like]));
        }
        $programs = $query->orderBy('title')->orderBy('id')->limit(31)->get(['id', 'title', 'institution']);

        return response()->json([
            'programs' => $programs->take(30)->map(fn (Program $program) => $this->programOption($program))->values(),
            'hasMore' => $programs->count() > 30,
        ])->header('Cache-Control', 'no-store');
    }

    public function updateEducationPathway(Request $request, Lead $lead, UnifiedCrmLeadActivity $activity): JsonResponse
    {
        $this->guard($request);
        $input = $request->validate([
            'version' => 'required|string|size:64',
            'programId' => 'sometimes|required_without:stage|integer|min:1',
            'stage' => ['sometimes', 'required_without:programId', Rule::in(Lead::EDUCATION_STAGES)],
        ]);
        abort_unless(isset($input['programId']) || isset($input['stage']), 422, 'Select a program or stage.');

        return DB::transaction(function () use ($lead, $input, $activity) {
            $lead = Lead::query()->lockForUpdate()->findOrFail($lead->id);
            $payload = json_decode(DB::table(self::TABLE)->where('id', 1)->value('payload'), true, 512, JSON_THROW_ON_ERROR);
            $accommodation = $payload['accommodationStages'][$lead->id] ?? 0;
            $metadata = $payload['people'][$lead->id] ?? [];
            $before = $this->project($lead, $accommodation);
            abort_unless(hash_equals($before['version'], $input['version']), 409, 'This contact changed. Reload before saving.');
            if (isset($input['programId']) && (int) $lead->education_pathway_program_id !== (int) $input['programId']) {
                $program = Program::query()->where('status', 'published')->find($input['programId']);
                if (! $program) {
                    throw ValidationException::withMessages(['programId' => 'Select a published catalog program.']);
                }
                $lead->educationPathwayProgram()->associate($program);
                $lead->preferred_course = $program->title;
                $lead->student_school = $program->institution;
            }

            $change = [];
            if (isset($input['stage'])) {
                $change['work'] = [0 => array_search($input['stage'], Lead::EDUCATION_STAGES, true)];
            }
            $this->applyChange($lead, $change);

            $after = $this->project($lead->refresh(), $accommodation);
            $event = $activity->record($before, $after, $metadata, $metadata, $this->stages(), []);

            return response()->json(['contact' => $after, 'activity' => $event])->header('Cache-Control', 'no-store');
        });
    }

    private function emailAccount(Request $request): array
    {
        $user = $request->user();

        $preferences = CrmEmailSignature::preferences($user);
        $connection = app(UnifiedCrmConnection::class);
        $gmail = app(UnifiedCrmGmail::class);
        return [
            'gmailConfigured' => $gmail->configured(),
            'gmailAddress' => $gmail->account($user)?->email,
            'name' => $user->name,
            'userId' => $user->id,
            'sender' => $connection->sender($user),
            'staffSender' => $connection->sender($user) !== '' && $connection->sender($user) !== $connection->sender(),
            'emailConfigured' => $connection->token() !== '' && $connection->sender($user) !== '',
            'staffLinked' => (bool) $connection->linkedStaffId($user),
            'staffEmail' => $user->email,
            'signature' => $preferences['signature'] ?? '',
            'signatureLines' => $preferences['signatureLines'] ?? null,
            'logoUrl' => $preferences['logoUrl'] ?? '',
            'logoAlt' => $preferences['logoAlt'] ?? '',
            'newMail' => $preferences['newMail'] ?? true,
            'replies' => $preferences['replies'] ?? false,
        ];
    }

    private function guardGmail(Request $request): void
    {
        abort_unless(\App\Support\UnifiedCrmAccess::enabled(), 404);
        abort_unless(\App\Support\UnifiedCrmAccess::staff($request->user()) && ! $request->attributes->has('user_view_actor'), 403);
    }

    public function staffEmail(Request $request)
    {
        $this->guardGmail($request);
        return response()->view('staff-email', $this->emailAccount($request))->header('Cache-Control', 'no-store');
    }

    public function connectGmail(Request $request, UnifiedCrmGmail $gmail): RedirectResponse
    {
        $this->guardGmail($request);
        abort_unless($gmail->configured(), 503, 'Gmail OAuth is not configured for this site.');
        $state = Str::random(64);
        $verifier = Str::random(64);
        $request->session()->put('crm_gmail_oauth', [
            'state' => $state, 'verifier' => $verifier, 'user' => $request->user()->id, 'expires' => now()->addMinutes(10)->timestamp,
        ]);

        return redirect()->away('https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $gmail->clientId(),
            'redirect_uri' => $gmail->redirectUri(),
            'response_type' => 'code', 'scope' => UnifiedCrmGmail::SEND_SCOPE.' '.UnifiedCrmGmail::READ_SCOPE,
            'state' => $state, 'access_type' => 'offline', 'prompt' => 'consent select_account',
            'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ], '', '&', PHP_QUERY_RFC3986));
    }

    public function gmailCallback(Request $request, UnifiedCrmGmail $gmail): RedirectResponse
    {
        $this->guardGmail($request);
        $pending = $request->session()->pull('crm_gmail_oauth');
        abort_unless($gmail->configured() && $pending && $pending['user'] === $request->user()->id
            && $pending['expires'] >= now()->timestamp && is_string($request->query('state'))
            && hash_equals($pending['state'], $request->query('state')), 403, 'Gmail authorization expired or could not be verified.');
        $target = ! $request->user()->isAdmin() ? url('/portal/staff-email').'?page=account' : route('portal.unified-crm', ['page' => 'account']);
        if (! is_string($request->query('code')) || $request->query('code') === '' || $request->query('error')) {
            return redirect()->to($target.'&gmail=cancelled');
        }
        try {
            $gmail->connect($request->user(), $request->query('code'), $gmail->redirectUri(), $pending['verifier']);
        } catch (Throwable) {
            return redirect()->to($target.'&gmail=failed');
        }

        return redirect()->to($target.'&gmail=connected');
    }

    public function disconnectGmail(Request $request, UnifiedCrmGmail $gmail): JsonResponse|RedirectResponse
    {
        $this->guardGmail($request);
        $gmail->disconnect($request->user());
        if (! $request->expectsJson()) {
            return redirect('/portal/staff-email?gmail=disconnected');
        }

        return response()->json($this->emailAccount($request))->header('Cache-Control', 'no-store');
    }

    public function checkEmailConnection(Request $request, UnifiedCrmConnection $connection): JsonResponse
    {
        $this->guard($request);
        $workspace = 'not_configured';
        if ($connection->token() && $connection->sender()) {
            try {
                $workspace = $connection->verify('messages') === 200 ? 'verified' : 'unverified';
            } catch (Throwable) {
                $workspace = 'unverified';
            }
        }

        return response()->json([
            'workspace' => $workspace,
            'staff' => $connection->checkStaffMembership($request->user()),
        ])->header('Cache-Control', 'no-store');
    }

    public function linkHighLevelAccount(Request $request, UnifiedCrmConnection $connection): JsonResponse
    {
        $this->guard($request);
        $status = $connection->linkExistingStaff($request->user());
        abort_unless($status === 'verified', $status === 'unverified' ? 503 : 422, match ($status) {
            'no_match' => 'No HighLevel staff account at the Luvep location matches your Luvep login email.',
            'ambiguous' => 'More than one HighLevel account matches. Ask your administrator to review the staff records.',
            default => 'Could not check HighLevel staff access. Ask your administrator to check the connection.',
        });

        return response()->json($this->emailAccount($request))->header('Cache-Control', 'no-store');
    }

    public function saveEmailAccount(Request $request): JsonResponse
    {
        $this->guard($request);
        $settings = $request->validate([
            'signature' => 'nullable|string|max:1500',
            'signatureLines' => 'sometimes|array|list|max:12',
            'signatureLines.*' => 'array:text,bold,italic,underline,url',
            'signatureLines.*.text' => 'present|nullable|string|max:1500',
            'signatureLines.*.bold' => 'sometimes|boolean',
            'signatureLines.*.italic' => 'sometimes|boolean',
            'signatureLines.*.underline' => 'sometimes|boolean',
            'signatureLines.*.url' => 'nullable|url:http,https|max:1024',
            'logoUrl' => 'nullable|url:https|max:1024',
            'logoAlt' => 'required_with:logoUrl|nullable|string|max:100',
            'newMail' => 'required|boolean',
            'replies' => 'required|boolean',
        ]);
        $settings['signature'] = trim($settings['signature'] ?? '');
        if (array_key_exists('signatureLines', $settings)) {
            $lines = array_filter($settings['signatureLines'], fn ($line) => trim($line['text'] ?? '') !== '');
            $settings['signatureLines'] = array_values($lines);
        }
        Setting::set('unified_crm_email.user.'.$request->user()->id, $settings, 'json');

        return response()->json($this->emailAccount($request))->header('Cache-Control', 'no-store');
    }

    private function openTasksToday(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $this->guard($request);
        $zone = $request->validate(['timezone' => 'required|timezone'])['timezone'];
        $start = now($zone)->startOfDay();

        return LeadTask::query()->assignedTo($request->user()->id)
            ->where('completed', false)->where('status', '!=', 'completed')
            ->where(fn ($q) => $q->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()))
            ->where('due_at', '>=', $start->copy()->utc())
            ->where('due_at', '<', $start->copy()->addDay()->utc());
    }

    public function todayTasks(Request $request): JsonResponse
    {
        $tasks = $this->openTasksToday($request)->orderBy('due_at')->orderBy('id')
            ->get(['id', 'title', 'due_at', 'lead_id', 'additional_lead_ids', 'additional_assignee_ids', 'assignee_id'])
            ->map(fn (LeadTask $task) => [
                'id' => $task->id,
                'title' => $task->title,
                'dueAt' => $task->due_at,
                'leadIds' => $task->allLeadIds(),
                'shared' => count($task->allAssigneeIds()) > 1,
            ]);

        return response()->json(['tasks' => $tasks, 'userId' => $request->user()->id])->header('Cache-Control', 'private, no-store');
    }

    public function completeTodayTask(Request $request, int $task): JsonResponse
    {
        $query = $this->openTasksToday($request);
        abort_if($request->attributes->has('user_view_actor'), 403);
        DB::transaction(function () use ($query, $task, $request) {
            $record = $query->lockForUpdate()->findOrFail($task);
            $record->update(['status' => 'completed', 'completed_by' => $request->user()->id]);
        });

        return response()->json(['completed' => $task]);
    }

    public function saveContactLayout(Request $request): JsonResponse
    {
        $this->guard($request);
        abort_if($request->attributes->has('user_view_actor'), 403);
        abort_if(strlen($request->getContent()) > 200000, 413);
        $data = $request->validate(['key' => 'required|string|max:180', 'grid' => 'present|array']);
        $key = 'unified_crm_layouts.user.'.$request->user()->id;
        $layouts = Setting::get($key, []);
        $layouts[$data['key']] = $data['grid'];
        Setting::set($key, $layouts, 'json');

        return response()->json(['saved' => true]);
    }

    public function show(Request $request, UnifiedCrmInbox $inbox, UnifiedCrmEmail $email, UnifiedCrmLeadActivity $activity): JsonResponse
    {
        $this->guard($request);
        $state = DB::table(self::TABLE)->where('id', 1)->first();
        $payload = json_decode($state->payload, true, 512, JSON_THROW_ON_ERROR);
        $people = Lead::query()->with(['agent:id,name', 'educationPathwayProgram:id,title,institution', 'crmAvatar:id,lead_id'])->orderBy('id')->get()->map(fn (Lead $lead) =>
            $this->project($lead, $payload['accommodationStages'][$lead->id] ?? 0));
        $people = $people->values();
        [$threads, $inboxStatus] = $this->conversations($request, $inbox, $people->all());
        $canAccessContactProfile = CaseRecordAccess::canManage($request);

        return response()->json([
            'emailAccount' => $this->emailAccount($request),
            'canAccessContactProfile' => $canAccessContactProfile,
            'people' => $people,
            'emailActivity' => (object) $email->activitySummaries($people->all()),
            'leadActivity' => (object) $activity->history($people->pluck('dbId')->all(), $canAccessContactProfile),
            'threads' => $threads,
            'stages' => $this->stages(),
            'educationHandoffStages' => Lead::EDUCATION_STAGES_IMMIGRATION,
            'inboxStatus' => $inboxStatus,
            'revision' => $state->revision,
            'personalLayouts' => (object) Setting::get('unified_crm_layouts.user.'.$request->user()->id, []),
            'state' => UnifiedCrmViews::visible(Arr::except($payload, ['accommodationStages']), $request->user()),
        ])->header('Cache-Control', 'no-store');
    }

    private function knownConversationKey(Request $request, string $key): string
    {
        return 'unified-crm-conversation:'.$request->user()->id.':'.$key;
    }

    private function conversations(Request $request, UnifiedCrmInbox $inbox, array $people): array
    {
        if (! $inbox->configured()) {
            return [[], 'Connect the ePathways HighLevel sub-account in Marketing Connectors to load social conversations.'];
        }

        try {
            $threads = [];
            foreach ($inbox->conversations() as $item) {
                $key = hash('sha256', 'highlevel:'.GhlConnection::LOCATION.':'.$item['id']);
                Cache::put($this->knownConversationKey($request, $key), [
                    $item['id'], $item['contactId'], $item['name'], $item['ch'],
                ], now()->addHour());
                $matches = $this->matchingContacts($item, $people);
                $threads[] = Arr::only($item, ['name', 'ch', 'snippet', 'updatedAt', 'email', 'phone']) + [
                    'key' => $key,
                    'matchedLeadId' => count($matches) === 1 ? $matches[0] : null,
                    'ambiguousMatch' => count($matches) > 1,
                ];
            }

            return [$threads, $threads ? null : 'HighLevel returned no recent conversations with a social message as the latest message.'];
        } catch (Throwable $exception) {
            return [[], 'HighLevel could not load the inbox. Check the connection and conversations.readonly permission.'];
        }
    }

    private function matchingContacts(array $item, array $people): array
    {
        $email = mb_strtolower(trim((string) $item['email']));
        $phone = $this->numberKey($item['phone']);
        $matches = [];
        foreach ($people as $person) {
            $details = $person['details'];
            if (($email !== '' && $email === mb_strtolower(trim($details['email']))) ||
                ($phone !== '' && in_array($phone, [$this->numberKey($details['phone']), $this->numberKey($details['whatsapp'])], true))) {
                $matches[] = $person['dbId'];
            }
        }

        return $matches;
    }

    public function messages(Request $request, string $key, UnifiedCrmInbox $inbox): JsonResponse
    {
        $this->guard($request);
        $item = Cache::get($this->knownConversationKey($request, $key));
        abort_unless($item && $inbox->configured(), 404);

        try {
            return response()->json(['messages' => $inbox->messages($item[0])])->header('Cache-Control', 'no-store');
        } catch (Throwable $exception) {
            return response()->json(['message' => 'Could not load HighLevel message history. Check the conversations/message.readonly permission.'], 502);
        }
    }

    public function replyAccess(Request $request, UnifiedCrmConnection $connection, UnifiedCrmInbox $inbox): JsonResponse
    {
        $this->guard($request);
        $status = $inbox->configured() ? $connection->socialReplyAccess($request->user())['status'] : 'unavailable';

        return response()->json(['status' => $status])->header('Cache-Control', 'no-store');
    }

    public function reply(Request $request, string $key, UnifiedCrmConnection $connection, UnifiedCrmInbox $inbox): JsonResponse
    {
        $this->guard($request);
        $input = $request->validate(['message' => 'required|string|max:2000', 'requestId' => 'required|uuid']);
        abort_unless($inbox->configured(), 503, 'The HighLevel inbox connection is unavailable.');
        $item = Cache::get($this->knownConversationKey($request, $key));
        abort_unless(isset($item[3]), 404, 'Refresh the inbox before replying.');

        $state = json_decode(DB::table(self::TABLE)->where('id', 1)->value('payload'), true, 512, JSON_THROW_ON_ERROR);
        abort_unless(empty($state['threads'][$key]['routes']), 403, 'This conversation has been moved out of Social Intake.');

        $access = $connection->socialReplyAccess($request->user());
        if ($access['status'] !== 'verified') {
            return response()->json([
                'status' => $access['status'],
                'message' => 'HighLevel reply access could not be verified.',
            ], $access['status'] === 'unverified' ? 503 : 403);
        }

        $requestKey = 'unified-crm-social-reply:'.$request->user()->id.':'.$input['requestId'];
        abort_unless(Cache::add($requestKey, true, now()->addHour()), 409,
            'This reply was already submitted. Check the conversation before sending again.');

        $message = $inbox->reply($item[0], $item[1], $item[3], $input['message'], $access);
        try {
            ActivityLog::record('crm.social_reply_sent', [
                'description' => 'Sent a Social Intake reply through HighLevel',
                'properties' => ['conversation_key' => $key, 'provider_message_id' => $message[4], 'channel' => $item[3]],
            ]);
        } catch (Throwable $exception) {
            report($exception);
        }

        return response()->json(['message' => $message], 201)->header('Cache-Control', 'no-store');
    }

    public function salesEmail(Request $request, Lead $lead, SalesCrmEmailAccess $access): View
    {
        $access->authorize($request->user(), $lead);

        return view('sales-crm-email', [
            'contact' => ['name' => trim($lead->first_name.' '.$lead->last_name), 'details' => ['email' => $lead->email]],
            'account' => $this->emailAccount($request),
            'historyUrl' => route('portal.sales.crm-email.history', $lead),
            'leadUrl' => route('portal.sales.leads.show', $lead->id),
        ]);
    }

    private function guardEmail(Request $request, Lead $lead): void
    {
        if ($request->routeIs('portal.sales.crm-email.*')) {
            app(SalesCrmEmailAccess::class)->authorize($request->user(), $lead);
        } else {
            $this->guard($request);
        }
    }

    public function emailHistory(Request $request, Lead $lead, UnifiedCrmEmail $email, UnifiedCrmGmail $gmail): JsonResponse
    {
        $this->guardEmail($request, $lead);

        $shared = $email->history($lead, $request->user());
        $personal = $gmail->history($lead);
        $events = collect($shared['emails'])->keyBy('id')->merge(collect($personal['emails'])->keyBy('id'));
        $account = $gmail->account($request->user());

        return response()->json([
            'emails' => $events->values(),
            'canSend' => $shared['canSend'],
            'canSendGmail' => $account !== null && $gmail->eligible($lead, $request->user()),
            'notice' => implode(' ', array_filter([$shared['notice'], $personal['notice']])),
        ])->header('Cache-Control', 'no-store');
    }

    public function sendEmail(Request $request, Lead $lead, UnifiedCrmEmail $email, UnifiedCrmGmail $gmail): JsonResponse
    {
        $this->guardEmail($request, $lead);
        $input = $request->validate([
            'requestId' => 'required|uuid',
            'to' => 'required|email:rfc|max:254',
            'cc' => 'sometimes|array|list|max:10',
            'cc.*' => 'required|email:rfc|max:254',
            'bcc' => 'sometimes|array|list|max:10',
            'bcc.*' => 'required|email:rfc|max:254',
            'mode' => 'sometimes|in:new,reply,forward',
            'originalId' => ['required_if:mode,reply,forward', 'string', 'max:100', 'regex:/^(?:gmail-)?[a-zA-Z0-9]+$/'],
            'senderKey' => 'sometimes|in:shared,gmail',
            'subject' => 'required|string|max:250',
            'body' => 'required|string|max:20000',
            'includeSignature' => 'sometimes|boolean',
        ]);

        if ($request->routeIs('portal.sales.crm-email.*')) {
            app(SalesCrmEmailAccess::class)->validateRecipients($lead, $input);
        }

        if (($input['senderKey'] ?? 'shared') === 'gmail') {
            return response()->json($gmail->send($lead, $request->user(), $input));
        }
        abort_if(str_starts_with($input['originalId'] ?? '', 'gmail-'), 422, 'Start a new email to switch senders.');

        return response()->json($email->send($lead, $request->user(), $input));
    }

    public function addUnassignedLead(Request $request): JsonResponse
    {
        $this->guard($request);
        $phoneRules = ['nullable', 'string', 'max:40', 'regex:/^[+0-9(). -]+$/'];
        $input = $request->validate([
            'firstName' => 'required|string|max:100',
            'lastName' => 'nullable|string|max:100',
            'source' => ['required', Rule::in(['registration', 'referral', 'manual', 'phone-inquiry', 'walk-in', 'other'])],
            'email' => 'required_without_all:phone,whatsapp|nullable|email:rfc|max:255',
            'phone' => $phoneRules,
            'whatsapp' => $phoneRules,
        ]);
        foreach (['phone', 'whatsapp'] as $key) {
            if (! empty($input[$key]) && ! preg_match('/^\d{8,15}$/', $this->numberKey($input[$key]))) {
                throw ValidationException::withMessages([$key => 'Enter a number with 8 to 15 digits, including the country code where applicable.']);
            }
        }

        return DB::transaction(function () use ($input) {
            // Serialize CRM lead creation with the Social Intake conversion path.
            DB::table(self::TABLE)->where('id', 1)->lockForUpdate()->first();
            $this->validateIdentity(Arr::only($input, ['email', 'phone', 'whatsapp']));
            $lead = new Lead([
                'lead_id' => $this->nextLeadCode(),
                'tracking_code' => Lead::generateTrackingCode(),
                'first_name' => trim($input['firstName']),
                'last_name' => trim($input['lastName'] ?? ''),
                'email' => isset($input['email']) ? mb_strtolower(trim($input['email'])) : null,
                'phone' => $input['phone'] ?? null,
                'whatsapp' => $input['whatsapp'] ?? null,
                'source' => $input['source'],
                'stage' => 'New Leads',
                'status' => 'New Leads',
            ]);
            $lead->saveQuietly();
            $log = ActivityLog::record('lead.crm_created', [
                'entity_type' => Lead::class,
                'entity_id' => $lead->id,
                'description' => 'Lead added to Unassigned leads',
            ]);

            return response()->json([
                'contact' => $this->project($lead->refresh()),
                'activity' => app(UnifiedCrmLeadActivity::class)->created($log),
            ], 201)->header('Cache-Control', 'no-store');
        });
    }

    public function save(Request $request, UnifiedCrmLeadActivity $activity): JsonResponse
    {
        $this->guard($request);
        $input = $request->validate([
            'revision' => 'required|integer|min:0',
            'changes' => 'present|array|max:2000',
            'changes.*.id' => 'required|integer|distinct',
            'changes.*.version' => 'required|string|size:64',
            'changes.*.details' => 'sometimes|array',
            'changes.*.work' => 'sometimes|array',
            'changes.*.portalData' => 'sometimes|array',
            'state' => 'required|array',
            'newLead' => 'sometimes|array:key,email,phone,whatsapp',
            'newLead.key' => ['required_with:newLead', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'newLead.email' => 'required_with:newLead|email:rfc|max:255',
            'newLead.phone' => 'nullable|string|max:40',
            'newLead.whatsapp' => 'nullable|string|max:40',
        ]);
        abort_if(strlen($request->getContent()) > 2_000_000, 413);
        Validator::make($input['state'], [
            'contactViews' => 'sometimes|array',
            'contactViews.*' => 'array',
            'contactViews.*.views' => 'present|array',
            'contactViews.*.views.*' => 'array',
            'contactViews.*.views.*.id' => 'required|string|max:100',
            'contactViews.*.views.*.access' => 'sometimes|in:personal,shared,locked',
            'people' => 'sometimes|array',
            'people.*' => 'array',
            'people.*.stage' => 'sometimes|in:New lead,Follow up,Qualified,Client,Not a fit',
            'people.*.customFieldValues' => 'sometimes|array',
        ])->validate();

        return DB::transaction(function () use ($input, $request, $activity) {
            $row = DB::table(self::TABLE)->where('id', 1)->lockForUpdate()->first();
            abort_if((int) $row->revision !== (int) $input['revision'], 409, 'Unified CRM changed in another session. Reload to continue.');
            $state = Arr::only($input['state'], ['contactGrids', 'contactViews', 'customContactFields', 'fieldAccess', 'people', 'threads']);
            $previous = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);
            if (isset($state['contactViews']) || isset($previous['contactViews'])) {
                $views = UnifiedCrmViews::merge($previous['contactViews'] ?? [], $state['contactViews'] ?? [], $request->user());
                abort_if($request->attributes->has('user_view_actor') && $views !== ($previous['contactViews'] ?? []), 403);
                $state['contactViews'] = $views;
            }
            // Accommodation stages belong to the local CRM preview.
            $accommodationStages = $previous['accommodationStages'] ?? [];
            $changed = [];
            $before = [];
            $after = [];
            foreach ($input['changes'] as $change) {
                $lead = Lead::query()->lockForUpdate()->findOrFail($change['id']);
                $before[$lead->id] = $this->project($lead, $accommodationStages[$lead->id] ?? 0);
                abort_if($before[$lead->id]['version'] !== $change['version'], 409, 'A lead changed in Luvep. Reload to continue.');
                $this->applyChange($lead, $change);
                if (isset($change['work'][3])) {
                    $accommodationStages[$lead->id] = $change['work'][3];
                }
                $after[$lead->id] = $this->project($lead->refresh(), $accommodationStages[$lead->id] ?? 0);
                $changed[] = $after[$lead->id];
            }

            $leadActivity = [];
            $oldPeople = $previous['people'] ?? [];
            $nextPeople = $state['people'] ?? [];
            $customLabels = $activity->customFieldLabels($previous['customContactFields'] ?? [], $state['customContactFields'] ?? []);
            $stages = $this->stages();
            $metadataChanges = array_filter(array_unique([...array_keys($oldPeople), ...array_keys($nextPeople)]),
                fn ($id) => Arr::only($oldPeople[$id] ?? [], ['stage', 'customFieldValues'])
                    !== Arr::only($nextPeople[$id] ?? [], ['stage', 'customFieldValues']));
            $metadataOnly = array_diff($metadataChanges, array_keys($after));
            foreach (Lead::query()->whereIntegerInRaw('id', $metadataOnly)->with(['agent:id,name', 'crmAvatar:id,lead_id'])->lockForUpdate()->get() as $lead) {
                $before[$lead->id] = $after[$lead->id] = $this->project($lead, $accommodationStages[$lead->id] ?? 0);
            }
            foreach ($after as $id => $person) {
                $event = $activity->record($before[$id], $person, $oldPeople[$id] ?? [], $nextPeople[$id] ?? [], $stages, $customLabels);
                if ($event) {
                    $leadActivity[$id][] = $event;
                }
            }

            $new = null;
            if (isset($input['newLead'])) {
                $draft = $input['newLead'];
                $providerThread = Cache::get($this->knownConversationKey($request, $draft['key']));
                abort_unless($providerThread, 422, 'Refresh the inbox before creating this lead.');
                abort_if(! empty($previous['threads'][$draft['key']]['leadId']) ||
                    ! empty($state['threads'][$draft['key']]['leadId']), 409, 'This conversation is already linked.');
                $details = Arr::only($draft, ['email', 'phone', 'whatsapp']);
                $this->validateIdentity($details);
                $name = preg_split('/\s+/', trim((string) $providerThread[2]), 2);
                $lead = new Lead([
                    'lead_id' => $this->nextLeadCode(),
                    'tracking_code' => Lead::generateTrackingCode(),
                    'first_name' => mb_substr($name[0] ?: 'Social', 0, 100),
                    'last_name' => mb_substr($name[1] ?? 'Inquiry', 0, 100),
                    'email' => mb_strtolower(trim($draft['email'])),
                    'phone' => $draft['phone'] ?? null,
                    'whatsapp' => $draft['whatsapp'] ?? null,
                    'stage' => 'New Leads', 'status' => 'New Leads', 'source' => 'social-inbox',
                ]);
                $lead->saveQuietly();
                $state['threads'][$draft['key']]['leadId'] = $lead->id;
                $new = $this->project($lead->refresh());
            }

            if ($accommodationStages !== []) {
                $state['accommodationStages'] = $accommodationStages;
            }
            $revision = $row->revision + 1;
            DB::table(self::TABLE)->where('id', 1)->update([
                'payload' => json_encode($state, JSON_THROW_ON_ERROR), 'revision' => $revision,
            ]);

            return response()->json([
                'revision' => $revision, 'changed' => $changed, 'newLead' => $new, 'leadActivity' => (object) $leadActivity,
            ]);
        });
    }

    private function nextLeadCode(): string
    {
        $next = (int) Lead::withTrashed()->max('id') + 1001;
        do {
            $code = 'LP-'.str_pad((string) $next++, 5, '0', STR_PAD_LEFT);
        } while (Lead::withTrashed()->where('lead_id', $code)->exists());

        return $code;
    }

    private function validateIdentity(array $details, ?int $except = null): void
    {
        Validator::make($details, [
            'email' => 'sometimes|nullable|email:rfc|max:255',
            'phone' => 'sometimes|nullable|string|max:40',
            'whatsapp' => 'sometimes|nullable|string|max:40',
            'country' => 'sometimes|nullable|string|max:120',
        ])->validate();

        $email = mb_strtolower(trim((string) ($details['email'] ?? '')));
        $numbers = array_filter(array_map(fn ($value) => $this->numberKey($value), Arr::only($details, ['phone', 'whatsapp'])));
        if ($email === '' && ! $numbers) {
            return;
        }
        foreach (Lead::whereKeyNot($except ?? 0)->select('id', 'email', 'phone', 'whatsapp')->cursor() as $other) {
            if (($email !== '' && $email === mb_strtolower(trim((string) $other->email))) ||
                array_intersect($numbers, [$this->numberKey($other->phone), $this->numberKey($other->whatsapp)])) {
                throw ValidationException::withMessages(['email' => 'Another Luvep lead has this email or number. Link the existing contact instead.']);
            }
        }
    }

    private function numberKey(?string $value): string
    {
        $digits = preg_replace('/\D/', '', (string) $value);
        $digits = preg_replace('/^00/', '', $digits);

        return strlen($digits) >= 8 ? $digits : '';
    }

    private function applyChange(Lead $lead, array $change): void
    {
        $details = Arr::only($change['details'] ?? [], array_keys(Arr::except(self::PROPERTIES, ['email'])));
        $this->validateIdentity($details, $lead->id);
        foreach ($details as $key => $value) {
            $lead->{self::PROPERTIES[$key]} = $value ?: null;
        }

        foreach (($change['portalData'] ?? []) as $index => $values) {
            abort_unless(is_array($values) && isset(self::SERVICE_FIELDS[$index]), 422);
            foreach (Arr::only($values, array_keys(self::SERVICE_FIELDS[$index])) as $key => $value) {
                $rules = match ($key) {
                    'lodged' => 'nullable|date_format:Y-m-d',
                    'score' => 'nullable|numeric|min:0|max:120',
                    'priority' => 'nullable|in:urgent,high,medium,low,done',
                    default => 'nullable|string|max:255',
                };
                Validator::make(['value' => $value], ['value' => $rules])->validate();
                $lead->{self::SERVICE_FIELDS[$index][$key]} = $value === '' ? null : $value;
            }
        }

        foreach (($change['work'] ?? []) as $index => $value) {
            abort_unless(isset(self::PORTALS[$index]), 422, 'Invalid portal.');
            [$flag, $prefix, $column, $department] = self::PORTALS[$index];
            if ($value === null) {
                abort_if($department === 'immigration' && in_array($lead->education_stage, Lead::EDUCATION_STAGES_IMMIGRATION, true),
                    422, 'Immigration is required by the education handoff.');
                $lead->$flag = false;
                continue;
            }
            abort_unless(is_int($value) && isset($this->stages()[$index][$value]), 422, 'Invalid portal stage.');
            $stage = $this->stages()[$index][$value];
            if (! $lead->$flag) {
                $lead->$flag = true;
                $lead->{$prefix.'_converted_at'} = now();
                $lead->{$prefix.'_converted_by'} = auth()->id();
            }
            if ($column && $lead->$column !== $stage) {
                $lead->$column = $stage;
                if ($department === 'education') {
                    app(EducationImmigrationHandoff::class)->prepare($lead, $stage);
                    $lead->stage_updated_at = now();
                    $lead->stage_updated_by = auth()->id();
                }
                $lead->pushStageHistory($department, $stage);
            }
        }

        if ($lead->isDirty()) {
            // The preview writes local lead records without triggering outbound automation.
            $lead->saveQuietly();
        }
    }
}
