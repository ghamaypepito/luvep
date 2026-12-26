<?php

namespace App\Services\Ghl;

use App\Models\Lead;
use App\Models\User;
use App\Services\SalesCrmEmailAccess;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class UnifiedCrmEmail
{
    public function __construct(private UnifiedCrmConnection $connection) {}

    private function client(): PendingRequest
    {
        return Http::baseUrl('https://services.leadconnectorhq.com')->withToken($this->connection->token())
            ->acceptJson()->withHeaders(['Version' => 'v3'])->withoutRedirecting()->connectTimeout(3)->timeout(8);
    }

    private function contactId(Lead $lead, bool $verifyProviderEmail = false): ?string
    {
        if (! $lead->email || ! $this->connection->token()) {
            return null;
        }

        $email = mb_strtolower(trim($lead->email));
        if (Lead::whereRaw('LOWER(TRIM(email)) = ?', [$email])->count() !== 1) {
            return null;
        }
        $contacts = $this->client()->get('/contacts/lookup', [
            'locationId' => GhlConnection::LOCATION, 'email' => $email, 'limit' => 2,
        ])->throw()->json('contacts');
        if (! is_array($contacts)) {
            throw new RuntimeException('Invalid HighLevel contact response.');
        }

        if (count($contacts) !== 1 || ($contacts[0]['locationId'] ?? null) !== GhlConnection::LOCATION) {
            return null;
        }

        if ($verifyProviderEmail && strcasecmp(trim((string) ($contacts[0]['email'] ?? '')), $email) !== 0) {
            return null;
        }

        return $contacts[0]['id'] ?? null;
    }

    public function activitySummaries(array $people): array
    {
        $activity = DB::table('unified_crm_email_sends as sends')
            ->whereIn('sends.lead_id', array_column($people, 'dbId'))
            ->where('sends.id', function ($query) {
                $query->select('latest.id')->from('unified_crm_email_sends as latest')
                    ->whereColumn('latest.lead_id', 'sends.lead_id')->where('latest.status', 'accepted')
                    ->orderByDesc('latest.created_at')->orderByDesc('latest.id')->limit(1);
            })
            ->get(['sends.lead_id', 'sends.provider_id', 'sends.created_at', 'sends.subject', 'sends.body', 'sends.sender_name', 'sends.recipient'])
            ->mapWithKeys(fn ($row) => [$row->lead_id => [
                'id' => $row->provider_id, 'at' => Carbon::parse($row->created_at)->toISOString(), 'incoming' => false,
                'subject' => $row->subject, 'excerpt' => Str::limit(Str::squish($row->body), 240, '…'),
                'actor' => $row->sender_name, 'to' => $row->recipient,
            ]])->all();

        if (! $this->connection->token()) {
            return $activity;
        }

        $peopleByEmail = collect($people)->groupBy(fn ($person) => mb_strtolower(trim($person['details']['email'])));
        try {
            $rows = $this->client()->get('/conversations/search', [
                'locationId' => GhlConnection::LOCATION, 'lastMessageType' => 'TYPE_EMAIL',
                'limit' => 100, 'sort' => 'desc', 'sortBy' => 'last_message_date',
            ])->throw()->json('conversations');
            foreach ($rows ?? [] as $row) {
                if (($row['locationId'] ?? null) !== GhlConnection::LOCATION ||
                    ($row['lastMessageType'] ?? null) !== 'TYPE_EMAIL' ||
                    ! in_array($row['lastMessageDirection'] ?? null, ['inbound', 'outbound'], true) ||
                    ! is_numeric($row['lastMessageDate'] ?? null)) {
                    continue;
                }
                $address = mb_strtolower(trim($row['email'] ?? ''));
                $matches = $peopleByEmail->get($address);
                if ($address === '' || $matches?->count() !== 1) {
                    continue;
                }
                $lead = $matches->first()['dbId'];
                $at = Carbon::createFromTimestampMs((int) $row['lastMessageDate'])->toISOString();
                if ($at > ($activity[$lead]['at'] ?? '')) {
                    $incoming = $row['lastMessageDirection'] === 'inbound';
                    $body = is_string($row['lastMessageBody'] ?? null) ? $row['lastMessageBody'] : '';
                    $activity[$lead] = [
                        'at' => $at, 'incoming' => $incoming,
                        ...$this->previewContent($body),
                        'contact' => $address,
                    ];
                }
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        return $activity;
    }

    public function history(Lead $lead, ?User $user = null): array
    {
        $sales = $user?->role === 'sales';
        abort_if($sales && ! app(SalesCrmEmailAccess::class)->available($user, $lead), 403);
        $local = DB::table('unified_crm_email_sends')->where('lead_id', $lead->id)
            ->where('status', 'accepted')->latest()->limit(50)->get()->keyBy('provider_id');
        $events = $local->map(fn ($send) => $this->localEvent($send))->all();
        $canSend = false;

        try {
            $contactId = $this->contactId($lead, $sales || app()->environment('production'));
            if (! $contactId) {
                return ['emails' => array_values($events), 'canSend' => false, 'notice' =>
                    $this->connection->token() ? 'A unique HighLevel contact with the same email is required.' : 'Connect HighLevel to load email history.'];
            }
            $canSend = (bool) $this->connection->sender($user) && ($sales || $this->connection->allowsRecipient($lead->email));
            $conversations = $this->client()->get('/conversations/search', [
                'locationId' => GhlConnection::LOCATION, 'contactId' => $contactId, 'limit' => 10,
            ])->throw()->json('conversations');
            if (! is_array($conversations)) {
                throw new RuntimeException('Invalid HighLevel conversation response.');
            }
            $ids = [];
            foreach ($conversations as $conversation) {
                if (($conversation['contactId'] ?? null) !== $contactId ||
                    ($conversation['locationId'] ?? null) !== GhlConnection::LOCATION || empty($conversation['id'])) {
                    continue;
                }
                $threads = $this->client()->get('/conversations/'.rawurlencode($conversation['id']).'/messages', [
                    'limit' => 10, 'type' => 'TYPE_EMAIL',
                ])->throw()->json('messages.messages');
                if (! is_array($threads)) {
                    throw new RuntimeException('Invalid HighLevel message response.');
                }
                foreach ($threads as $thread) {
                    foreach (data_get($thread, 'meta.email.messageIds', []) as $id) {
                        $ids[$id] = true;
                    }
                }
            }
            $identities = User::withTrashed()->whereNotNull('highlevel_user_id')->pluck('name', 'highlevel_user_id');
            foreach (array_slice(array_keys($ids), 0, 20) as $id) {
                $email = $this->client()->get('/conversations/messages/email/'.rawurlencode((string) $id))->throw()->json('emailMessage');
                if (! is_array($email) || ($email['id'] ?? null) !== $id || ($email['contactId'] ?? null) !== $contactId ||
                    ($email['locationId'] ?? null) !== GhlConnection::LOCATION) {
                    continue;
                }
                $incoming = ($email['direction'] ?? null) === 'inbound';
                $from = $this->address($email['from'] ?? '');
                $staffId = $email['userId'] ?? null;
                if (! $incoming && ! isset($local[$id]) && is_string($staffId) && $staffId !== '' && ! $identities->has($staffId)) {
                    $identities->put($staffId, $this->staffName($staffId));
                }
                $actor = $incoming ? null : ($events[$id]['actor'] ?? $identities->get($staffId));
                $events[$id] = [
                    'id' => $id, 'at' => $email['dateAdded'] ?? null, 'incoming' => $incoming,
                    'cc' => $this->address($email['cc'] ?? []),
                    'from' => $from, 'to' => $this->address($email['to'] ?? ''),
                    'subject' => $email['subject'] ?? 'Email',
                    'body' => html_entity_decode(strip_tags(preg_replace('/<br\s*\/?\s*>/i', "\n", $email['body'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'actor' => $actor, 'source' => isset($local[$id]) ? 'Luvep' : 'HighLevel',
                    'matchKey' => $this->previewContent($email['body'] ?? '')['matchKey'],
                ];
            }
        } catch (Throwable $exception) {
            return ['emails' => array_values($events), 'canSend' => $canSend, 'notice' => 'Could not finish loading HighLevel email history. Check the connection and try refreshing.'];
        }

        return ['emails' => array_values($events), 'canSend' => $canSend, 'notice' => null];
    }

    private function staffName(string $id): ?string
    {
        $token = $this->connection->staffToken();
        if (! $token || ! ctype_alnum($id)) {
            return null;
        }
        try {
            $user = Http::withToken($token)->acceptJson()->withHeaders(['Version' => 'v3'])
                ->withoutRedirecting()->timeout(3)->get('https://services.leadconnectorhq.com/users/'.$id)
                ->throw()->json();
            return ($user['id'] ?? null) === $id && in_array(GhlConnection::LOCATION, $user['roles']['locationIds'] ?? [], true)
                ? ($user['name'] ?? null) : null;
        } catch (Throwable) {
            // A missing staff profile must not hide the email history.
            return null;
        }
    }

    private function address(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_array($value)) {
            return implode(', ', array_filter(array_map(fn ($item) => is_array($item)
                ? ($item['email'] ?? '') : (is_string($item) ? $item : ''), array_is_list($value) ? $value : [$value])));
        }

        return '';
    }

    public function send(Lead $lead, User $user, array $input): array
    {
        $sender = $this->connection->sender($user);
        $sales = $user->role === 'sales';
        if ($sales) {
            $access = app(SalesCrmEmailAccess::class);
            abort_unless($access->available($user, $lead), 403);
            $access->validateRecipients($lead, $input);
        } else {
            abort_unless($this->connection->allowsRecipient($lead->email), 422, 'This contact is not an authorized recipient.');
        }
        abort_unless($sender && $this->connection->token(), 422, 'HighLevel email sending is disabled.');
        try {
            $contact = $this->contactId($lead, $sales || app()->environment('production'));
        } catch (Throwable $exception) {
            abort(502, 'Could not verify the recipient in HighLevel. No email was submitted.');
        }
        abort_unless($contact, 422, 'Link a unique HighLevel contact before sending email.');
        $mode = $input['mode'] ?? 'new';
        $to = $input['to'] ?? $lead->email;
        $copies = array_map('trim', explode(',', strtolower((string) config('services.ghl.crm_test_copies'))));
        $allowed = ($sales || ! $this->connection->recipient()) ? [strtolower(trim($lead->email))] : [strtolower($this->connection->recipient()), ...$copies];
        $recipients = array_map('strtolower', [$to, ...($input['cc'] ?? []), ...($input['bcc'] ?? [])]);
        abort_if(array_diff($recipients, $allowed), 422, 'Only authorized addresses can receive emails, including CC and BCC.');
        abort_if(count(array_unique($recipients)) !== count($recipients), 422, 'Use each address only once across To, CC and BCC.');
        abort_if($mode !== 'forward' && strcasecmp($to, $lead->email) !== 0, 422, 'Reply to this contact only.');
        $options = [];
        if (! empty($input['cc'])) {
            $options['emailCc'] = $input['cc'];
        }
        if (! empty($input['bcc'])) {
            $options['emailBcc'] = $input['bcc'];
        }
        if ($mode !== 'new') {
            $originalId = $input['originalId'];
            try {
                $original = $this->client()->get('/conversations/messages/email/'.rawurlencode($originalId))->throw()->json('emailMessage');
            } catch (Throwable) {
                abort(502, 'Could not verify the original email. Nothing sent.');
            }
            abort_unless(($original['id'] ?? null) === $originalId && ($original['contactId'] ?? null) === $contact
                && ($original['locationId'] ?? null) === GhlConnection::LOCATION && ! empty($original['threadId']),
                422, 'Original email does not match this contact.');
            if ($mode === 'reply') {
                $options += ['replyMessageId' => $originalId, 'threadId' => $original['threadId'], 'emailReplyMode' => 'reply'];
            } else {
                $options['forward'] = [
                    'isForwarded' => true, 'forwardWholeThread' => false, 'messageId' => $original['threadId'],
                    'emailMessageId' => $originalId, 'sourceContactId' => $contact, 'toEmail' => $to,
                ];
            }
        }
        $id = $input['requestId'];
        $existing = DB::table('unified_crm_email_sends')->where('id', $id)->first();
        if ($existing) {
            abort_unless((int) $existing->user_id === $user->id && (int) $existing->lead_id === $lead->id &&
                $existing->status === 'accepted', 409, 'This send was already attempted. Check HighLevel before sending it again.');

            return $this->localEvent($existing);
        }

        $signature = ! empty($input['includeSignature']) ? CrmEmailSignature::render($user) : null;
        $hasSignature = ! empty($signature['text']);
        $body = $input['body'].($hasSignature ? "\n\n".$signature['text'] : '');
        $html = nl2br(e($input['body']), false).($hasSignature ? '<br><br>'.$signature['html'] : '');

        $created = DB::table('unified_crm_email_sends')->insertOrIgnore([
            'id' => $id, 'lead_id' => $lead->id, 'user_id' => $user->id, 'sender_name' => $user->name,
            'recipient' => $to, 'subject' => $input['subject'], 'body' => $body,
            'created_at' => now(), 'updated_at' => now(), 'status' => 'pending',
        ]);
        abort_unless($created, 409, 'This send is already in progress.');

        try {
            $sent = $this->client()->post('/conversations/messages', [
                'type' => 'Email', 'contactId' => $contact, 'emailFrom' => $sender, 'emailTo' => $to,
                ...$options,
                'subject' => $input['subject'], 'html' => $html,
            ])->throw()->json();
            $providerId = $sent['emailMessageId'] ?? $sent['messageId'] ?? null;
            if (! $providerId) {
                throw new RuntimeException('HighLevel did not return an email ID.');
            }
            DB::table('unified_crm_email_sends')->where('id', $id)->update([
                'status' => 'accepted', 'provider_id' => $providerId, 'updated_at' => now(),
            ]);
        } catch (Throwable $exception) {
            DB::table('unified_crm_email_sends')->where('id', $id)->update(['status' => 'needs_review']);
            abort(502, 'HighLevel did not confirm this email. Check its conversation before sending again.');
        }

        return $this->localEvent(DB::table('unified_crm_email_sends')->where('id', $id)->first());
    }

    private function previewContent(string $body): array
    {
        $body = preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is', '', $body);
        $body = preg_replace('~<br\b[^>]*>|</(?:p|div|li|tr)>~i', ' ', $body);
        $text = Str::squish(html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return [
            'excerpt' => Str::limit($text, 240, '…'),
            'matchKey' => $text === '' ? null : hash_hmac('sha256', mb_substr($text, 0, 96), (string) config('app.key')),
        ];
    }

    private function localEvent(object $send): array
    {
        return [
            'id' => $send->provider_id, 'at' => \Illuminate\Support\Carbon::parse($send->created_at)->toISOString(),
            'incoming' => false, 'to' => $send->recipient, 'subject' => $send->subject, 'body' => $send->body,
            'actor' => $send->sender_name, 'source' => $send->gmail_sender ? 'Gmail' : 'Luvep',
            'senderKey' => $send->gmail_sender ? 'gmail' : 'shared', 'mailbox' => $send->gmail_sender,
            'from' => $send->gmail_sender,
        ];
    }
}
