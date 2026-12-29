<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\EoiSubmission;
use App\Models\MessageLog;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\Accommodation\ComposeContacts;
use App\Services\Accommodation\ExaltEmailTemplates;
use App\Services\Accommodation\OnboardingEmailMilestones;
use App\Services\Accommodation\ViewingSchedule;
use App\Services\CommunicationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Compose module — write a one-off email and send it to picked leads and/or any
 * typed addresses, with a left-hand history of Compose-sent emails to preview.
 * Reuses the template body editor (WYSIWYG + Unlayer builder). Sent through
 * CommunicationService::sendComposedEmail.
 */
class ComposeController extends Controller
{
    public function index(Request $request)
    {
        $ctx = $this->context($request);
        $accommodation = $this->isAccommodation($request);
        $searchable = $accommodation || $request->routeIs('portal.education.compose');
        $sentSearch = $searchable ? trim($request->validate(['sent_search' => 'nullable|string|max:150'])['sent_search'] ?? '') : '';
        $sent = $accommodation ? $this->accommodationHistory($sentSearch) : $this->sentList($request, $sentSearch);
        $templates = $this->composeTemplates($request);

        return inertia($ctx['component'], [
            'partnerRecipient' => ($partner = $this->partnerRecipient($request)) ? ['id' => $partner->id, 'name' => $partner->name, 'email' => $partner->email] : null,
            'basePath' => $ctx['basePath'],
            'canCc' => $this->canCc($request),
            'sent' => $sent instanceof LengthAwarePaginator ? $sent->items() : $sent,
            ...($searchable ? [
                'sentSearch' => $sentSearch,
                'sentPages' => $sent instanceof LengthAwarePaginator
                    ? ['previous' => $sent->previousPageUrl(), 'next' => $sent->nextPageUrl()]
                    : [],
            ] : []),
            'templates' => $templates,
            ...($accommodation && $request->has('onboarding') ? [
                'onboardingDraft' => $this->onboardingDraft($request, $templates),
            ] : []),
        ]);
    }

    private function onboardingDraft(Request $request, $templates): ?array
    {
        abort_unless(ViewingSchedule::staffCanManage($request->user()), 403);
        $id = $request->validate(['onboarding' => 'required|integer'])['onboarding'];
        $source = EoiSubmission::findOrFail($id);
        $key = OnboardingEmailMilestones::TEMPLATE_BY_STATUS[$source->status] ?? null;
        $template = $templates->firstWhere('key', $key);
        if (! $key || ! $template || $source->welcome_email_sent_at) {
            return null;
        }

        return [
            'id' => $source->id, 'name' => $source->full_legal_name, 'email' => $source->email,
            'template_id' => $template->id,
            'action_id' => match ($key) {
                'exalt_client_02' => $source->property_id,
                'exalt_client_04' => $source->id,
                'exalt_client_08' => $source->converted_to_tenant_id,
                default => null,
            },
        ];
    }

    private function composeTemplateQuery(Request $request, bool $accommodation): Builder
    {
        return MessageTemplate::active()->availableTo($request->user())
            ->when($accommodation, fn ($query) => $query->forDepartment('accommodation'))
            ->when(! $accommodation, fn ($query) => $query->where(fn ($other) => $other
                ->where('department', '!=', 'accommodation')->orWhereNull('department')
                ->orWhereNull('key')->orWhereNotIn('key', ExaltEmailTemplates::KEYS)))
            ->whereJsonContains('channels', 'email')
            ->whereNotNull('email_body')->where('email_body', '!=', '');
    }

    private function composeTemplates(Request $request)
    {
        $accommodation = $this->isAccommodation($request);
        $templates = $this->composeTemplateQuery($request, $accommodation)
            ->orderBy('name')
            ->get(['id', 'key', 'name', 'department', 'email_subject', 'email_body', 'design_json']);

        return ($accommodation ? ExaltEmailTemplates::sort($templates) : $templates)->map(function (MessageTemplate $template) use ($accommodation) {
            if (! preg_match('/<[a-z][\s\S]*>/i', $template->email_body)) {
                // Markdown percent-encodes the merge fields used as link destinations.
                $template->email_body = preg_replace('/%7B%7B([a-z0-9_.]+)%7D%7D/i', '{{$1}}', Str::markdown($template->email_body));
            }
            if ($accommodation && in_array($template->key, ExaltEmailTemplates::KEYS, true)) {
                $template->exalt = app(ExaltEmailTemplates::class)->metadata($template);
            }

            return $template->makeHidden('key');
        });
    }

    public function send(Request $request, CommunicationService $comms)
    {
        $accommodation = $this->isAccommodation($request);
        $educationCompose = $request->routeIs('portal.education.compose.send') && $this->canCc($request);

        $data = $request->validate([
            'template_id' => [$educationCompose ? 'nullable' : 'prohibited', 'integer'],
            'lead_ids' => [$accommodation ? 'prohibited' : 'nullable', 'array', 'max:50'],
            'lead_ids.*' => ['integer', 'exists:leads,id'],
            'contact_keys' => [$accommodation ? 'nullable' : 'prohibited', 'array', 'max:50'],
            'contact_keys.*' => ['string', 'distinct', 'regex:/^(tenant|manager|owner):[1-9][0-9]{0,17}$/D'],
            'contact_addresses' => [$accommodation ? 'nullable' : 'prohibited', 'array', 'max:50'],
            'contact_addresses.*' => ['required', 'email', 'max:255'],
            'emails' => ['nullable', 'array', 'max:50'],
            'emails.*' => ['email'],
            'cc' => [$this->canCc($request) ? 'nullable' : 'prohibited', 'array', 'max:10'],
            'cc.*' => ['required', 'string', 'max:254', 'email:filter'],
            'subject' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string'],
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => ['file', 'max:10240'],
        ]);

        $template = isset($data['template_id']) ? $this->composeTemplateQuery($request, false)->find($data['template_id']) : null;
        if (isset($data['template_id']) && ! $template) {
            throw ValidationException::withMessages(['template_id' => 'This email template is no longer available. Start a new draft or select another template.']);
        }

        $leadIds = $data['lead_ids'] ?? [];
        $emails = array_values(array_unique(array_map('strtolower', $data['emails'] ?? [])));
        $keys = $data['contact_keys'] ?? [];
        $contacts = $accommodation ? app(ComposeContacts::class)->resolve($keys) : collect();
        $confirmedAddresses = $data['contact_addresses'] ?? [];
        if ($contacts->count() !== count($keys) || $contacts->contains(
            fn ($contact) => $contact['email'] !== strtolower(trim((string) ($confirmedAddresses[$contact['id']] ?? '')))
        )) {
            throw ValidationException::withMessages(['contact_keys' => 'A selected contact has changed. Search for it again before sending.']);
        }
        if (empty($leadIds) && empty($emails) && $contacts->isEmpty()) {
            return back()->withErrors(['error' => 'Add at least one recipient.']);
        }

        $leads = $this->recipientLeads($request)->whereIn('id', $leadIds)->get();
        abort_unless($leads->count() === count(array_unique($leadIds)), 403, 'You do not have access to one or more recipients.');

        $cc = collect($data['cc'] ?? [])->map(fn (string $address) => strtolower(trim($address)))->unique();
        if ($cc->isNotEmpty() && ! $request->routeIs('portal.education.compose.send')) {
            $toAddresses = collect($emails)->merge($leads->pluck('email'))->merge($contacts->pluck('email'))
                ->filter()->map(fn (string $address) => strtolower(trim($address)));
            $cc = $cc->diff($toAddresses);
        }
        // Each primary recipient gets their own message with its existing merge fields.
        $ccFor = fn (string $to) => $cc->reject(fn (string $address) => $address === strtolower(trim($to)))->implode(', ') ?: null;

        $partner = $this->partnerRecipient($request);
        if ($partner && ($leadIds || count($emails) !== 1 || $emails[0] !== mb_strtolower(trim($partner->email)))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['emails' => 'Partner tracking requires the selected partner as the only recipient.']);
        }
        $subject = $data['subject'] ?? '';
        $body = $data['body'];
        // A visual-builder body is a complete HTML document → send self-contained.
        $rawHtml = (bool) preg_match('/^\s*<(!doctype|html)\b/i', $body);

        // Store attachments once, shared across recipients.
        $attachments = [];
        foreach ($request->file('attachments', []) as $file) {
            $path = $file->store('compose-attachments', 'local');
            if ($accommodation && ! $path) {
                Storage::disk('local')->delete(array_column($attachments, 'path'));
                throw ValidationException::withMessages(['attachments' => 'Could not store the attachments. Please try again.']);
            }
            $attachments[] = ['path' => $path, 'name' => $file->getClientOriginalName()];
        }

        $sent = collect();

        // Lead recipients — substitute {{variables}} against each lead.
        foreach ($leads as $lead) {
            if (empty($lead->email)) {
                continue;
            }
            $sent->push($comms->sendComposedEmail(
                $lead->email,
                $comms->render($lead, $subject),
                $comms->render($lead, $body, [], true),
                $attachments,
                $rawHtml,
                $lead->id,
                cc: $ccFor($lead->email),
                brandingTemplate: $template,
            ));
        }

        // Typed addresses — no lead context, so strip any {{variables}}.
        $strip = fn ($t) => preg_replace('/\{\{.*?\}\}/s', '', (string) $t);
        if ($accommodation) {
            $recipients = $contacts->pluck('name', 'email')->union(array_fill_keys($emails, null));
            $tenantContacts = $contacts->groupBy('email');
            foreach ($recipients as $email => $name) {
                $matches = $tenantContacts->get($email, collect());
                $contact = $matches->count() === 1 ? $matches->first() : null;
                $record = $contact && str_starts_with($contact['id'], 'tenant:')
                    ? ['type' => 'tenant', 'id' => (int) substr($contact['id'], 7)] : null;
                $comms->sendComposedEmail($email, $strip($subject), $strip($body), $attachments, $rawHtml,
                    cc: $ccFor($email), accommodation: ['recipient_name' => $name, 'communications_record' => $record]);
            }

            return back()->with('success', 'Email queued for '.$recipients->count().' recipient'.($recipients->count() === 1 ? '' : 's').'.');
        }
        foreach ($emails as $email) {
            $sent->push($comms->sendComposedEmail($email, $strip($subject), $strip($body), $attachments, $rawHtml, null,
                cc: $ccFor($email), partnerId: $partner?->id, brandingTemplate: $template));
        }

        $count = $sent->count();
        if ($educationCompose) {
            $failed = $sent->where('status', MessageLog::STATUS_FAILED)->count();
            if ($count === $failed) {
                return back()->withErrors(['error' => 'No email was submitted. Check the recipients and message history.']);
            }
            if ($failed) {
                return back()->with('error', ($count - $failed)." submitted for delivery. {$failed} failed. Check the message history before retrying.");
            }

            return back()->with('success', "Email submitted for delivery to {$count} recipient".($count === 1 ? '' : 's').'.');
        }

        return back()->with('success', "Email sent to {$count} recipient".($count === 1 ? '' : 's').'.');
    }

    /** Image upload for the Compose builder (Unlayer asset manager). */
    public function uploadImage(Request $request)
    {
        $this->context($request);

        $request->validate([
            'files' => ['required', 'array', 'max:10'],
            'files.*' => ['image', 'mimes:jpg,jpeg,png,gif,webp', 'max:5120'],
        ]);

        $out = [];
        foreach ($request->file('files', []) as $file) {
            $path = $file->store('email-assets', 'public');
            $out[] = ['src' => Storage::disk('public')->url($path)];
        }

        return response()->json(['data' => $out]);
    }

    /** Typeahead for the recipient picker — leads with an email, by name/email/id. */
    public function searchLeads(Request $request)
    {
        if ($this->isAccommodation($request)) {
            return response()->json(['leads' => []]);
        }

        $q = trim((string) $request->query('q', ''));
        if (strlen($q) < 2) {
            return response()->json(['leads' => []]);
        }

        $leads = $this->recipientLeads($request)->whereNotNull('email')->where('email', '!=', '')
            ->where(function ($w) use ($q) {
                $w->where('first_name', 'like', "%{$q}%")
                    ->orWhere('last_name', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%")
                    ->orWhere('lead_id', 'like', "%{$q}%");
            })
            ->orderBy('first_name')
            ->limit(10)
            ->get(['id', 'first_name', 'last_name', 'email'])
            ->map(fn (Lead $l) => [
                'id' => $l->id,
                'name' => trim("{$l->first_name} {$l->last_name}") ?: $l->email,
                'email' => $l->email,
            ]);

        return response()->json(['leads' => $leads]);
    }

    public function searchAccommodationContacts(Request $request, ComposeContacts $contacts)
    {
        $data = $request->validate([
            'type' => ['required', \Illuminate\Validation\Rule::in(ComposeContacts::TYPES)],
            'q' => 'nullable|string|max:150',
        ]);

        return response()->json(['contacts' => $contacts->search($data['type'], trim($data['q'] ?? ''))]);
    }

    public function downloadAccommodationAttachment(int $message, int $index)
    {
        $log = $this->accommodationLogs()->findOrFail($message);
        $attachment = $log->compose_details['attachments'][$index] ?? null;
        $path = $attachment['path'] ?? null;
        abort_unless(is_string($path) && str_starts_with($path, 'compose-attachments/') && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, $attachment['name']);
    }

    private function accommodationLogs(): Builder
    {
        return MessageLog::query()->where('channel', MessageLog::CHANNEL_EMAIL)
            ->where('source', MessageLog::SOURCE_ACCOMMODATION_COMPOSE);
    }

    private function accommodationHistory(string $search)
    {
        $pattern = $this->sentSearchPattern($search);
        $logs = $this->accommodationLogs();
        $recipientName = $logs->getQuery()->getGrammar()->wrap('compose_details->recipient_name');

        return $logs
            ->when($search !== '', fn ($query) => $query->where(fn ($matches) => $matches
                ->whereRaw("LOWER(subject) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(recipient_address) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER({$recipientName}) LIKE ? ESCAPE '!'", [$pattern])))
            ->latest()->orderByDesc('id')->paginate(25, pageName: 'sent_page')
            ->appends($search === '' ? [] : ['sent_search' => $search])
            ->through(function (MessageLog $message) {
                $details = $message->compose_details ?? [];

                return [
                    'id' => $message->id, 'to' => $message->recipient_address, 'to_name' => $details['recipient_name'] ?? null,
                    'subject' => $message->subject, 'body' => $message->body, 'status' => $message->status,
                    'sender' => $details['sender'] ?? null, 'from_name' => $details['from_name'] ?? null, 'from_email' => $details['from_email'] ?? null,
                    'created_at' => $message->created_at?->toIso8601String(), 'sent_at' => $message->sent_at?->toIso8601String(),
                    'attachments' => collect($details['attachments'] ?? [])->map(fn ($attachment, $index) => [
                        'name' => $attachment['name'],
                        'url' => route('portal.accommodation.compose.sent.attachment', [$message->id, $index], false),
                    ])->values(),
                ];
            });
    }

    private function sentSearchPattern(string $search): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%';
    }

    private function recipientLeads(Request $request): Builder
    {
        $user = $request->user();
        $query = Lead::query();
        if (in_array($user->role, ['agent', User::ROLE_SUB_AGENT], true)) {
            $ownerId = $user->role === 'agent' ? $user->id : $user->parent_agent_id;
            $query->where('agent_id', $ownerId ?? 0);
        }

        return $query;
    }

    /** External partners see their own sends, with current lead access enforced. */
    private function sentList(Request $request, string $search)
    {
        $canReadPartnerMail = app(\App\Services\PartnerActivityTracker::class)->canAccess($request->user())
            && ! $request->attributes->get('user_view_actor');

        $logs = MessageLog::where('channel', MessageLog::CHANNEL_EMAIL)
            ->where(fn ($sources) => $sources->where('source', 'compose')
                ->when($canReadPartnerMail, fn ($allowed) => $allowed->orWhere('source', 'partner-tracker')))
            ->when(in_array($request->user()->role, ['agent', User::ROLE_SUB_AGENT], true), fn ($query) => $query
                ->where('triggered_by_user_id', $request->user()->id)
                ->where(fn ($recipients) => $recipients->where('recipient_type', 'raw')
                    ->orWhere(fn ($leads) => $leads->where('recipient_type', 'lead')
                        ->whereIn('recipient_id', $this->recipientLeads($request)->select('id')))))
            ->with(['lead:id,first_name,last_name', 'triggeredBy:id,name'])
            ->latest();

        $present = fn (MessageLog $m) => [
            'id' => $m->id,
            'to' => $m->recipient_address,
            'to_name' => ($m->recipient_type === 'lead' && $m->lead)
                ? trim("{$m->lead->first_name} {$m->lead->last_name}") : null,
            'subject' => $m->subject,
            'body' => $m->body,
            'status' => $m->status,
            ...($request->routeIs('portal.education.compose') && $this->canCc($request) ? [
                'sent_at' => $m->sent_at?->toIso8601String(),
                'message_id' => $m->provider_message_id,
            ] : []),
            'sender' => $m->triggeredBy?->name,
            'created_at' => optional($m->created_at)->toIso8601String(),
        ];

        if ($search === '') {
            return $logs->limit(100)->get()->map($present);
        }

        $pattern = $this->sentSearchPattern($search);
        $fullName = $logs->getQuery()->getConnection()->getDriverName() === 'sqlite'
            ? "COALESCE(first_name, '') || ' ' || COALESCE(last_name, '')"
            : "CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, ''))";

        return $logs->where(fn ($matches) => $matches
            ->whereRaw("LOWER(subject) LIKE ? ESCAPE '!'", [$pattern])
            ->orWhereRaw("LOWER(recipient_address) LIKE ? ESCAPE '!'", [$pattern])
            ->orWhere(fn ($recipients) => $recipients->where('recipient_type', 'lead')
                ->whereHas('lead', fn ($lead) => $lead->whereRaw("LOWER(TRIM({$fullName})) LIKE ? ESCAPE '!'", [$pattern]))))
            ->orderByDesc('id')
            ->paginate(25, pageName: 'sent_page')
            ->appends(['sent_search' => $search, ...$request->only('partner_id')])
            ->through($present);
    }

    private function partnerRecipient(Request $request): ?User
    {
        if (! $request->filled('partner_id')) {
            return null;
        }
        abort_unless($this->context($request)['basePath'] === '/portal/education/compose', 403);
        app(\App\Services\PartnerActivityTracker::class)->authorize($request);
        $id = $request->validate(['partner_id' => 'required|integer'])['partner_id'];
        $partner = User::where('role', 'agent')->findOrFail($id);
        if (! filter_var($partner->email, FILTER_VALIDATE_EMAIL)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['partner_id' => 'Add a valid email to the partner account first.']);
        }

        return $partner;
    }

    /** Resolve the acting view context (admin vs a department portal) from the route. */
    private function context(Request $request): array
    {
        $name = (string) $request->route()?->getName();

        if (str_starts_with($name, 'portal.')) {
            $dept = explode('.', $name)[1] ?? null;
            if (in_array($dept, User::PORTAL_ROLES, true)) {
                return [
                    'basePath' => "/portal/{$dept}/compose",
                    'component' => "portal/{$dept}/Compose",
                ];
            }
        }

        return ['basePath' => '/admin/email/compose', 'component' => 'admin/email/Compose'];
    }

    private function isAccommodation(Request $request): bool
    {
        return $this->context($request)['basePath'] === '/portal/accommodation/compose';
    }

    private function canCc(Request $request): bool
    {
        $user = $request->user();

        return $request->routeIs(
            'portal.education.compose', 'portal.education.compose.send',
            'portal.immigration.compose', 'portal.immigration.compose.send',
            'portal.accommodation.compose', 'portal.accommodation.compose.send',
        )
            && $user->is_active && in_array($user->role, config('hr.internal_roles'), true)
            && ! $request->filled('partner_id');
    }
}
