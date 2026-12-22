<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\User;
use App\Services\Ghl\CrmEmailSignature;
use App\Services\Ghl\UnifiedCrmConnection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

class UnifiedCrmGmail
{
    public const SEND_SCOPE = 'https://www.googleapis.com/auth/gmail.send';

    public const READ_SCOPE = 'https://www.googleapis.com/auth/gmail.readonly';

    private const ACCOUNTS = 'unified_crm_gmail_accounts';

    private const SENDS = 'unified_crm_email_sends';

    private function credential(string $key): string
    {
        if (config('services.crm_gmail.client_id')) {
            return (string) config('services.crm_gmail.'.$key);
        }
        $encrypted = \App\Models\Setting::get('unified_crm_gmail.'.$key);
        try {
            return $encrypted ? Crypt::decryptString($encrypted) : '';
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            return '';
        }
    }

    public function clientId(): string
    {
        return $this->credential('client_id');
    }

    public function redirectUri(): string
    {
        return app()->environment('production') ? 'https://luvep.com/portal/unified-crm/gmail/callback'
            : config('services.crm_gmail.redirect_uri');
    }

    public function configured(): bool
    {
        return \App\Support\UnifiedCrmAccess::enabled() && $this->clientId()
            && $this->credential('client_secret');
    }

    public function account(User $user): ?object
    {
        return $this->configured() ? DB::table(self::ACCOUNTS)->where('user_id', $user->id)->first() : null;
    }

    private function googleToken(array $parameters): array
    {
        return Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/token', [
            'client_id' => $this->clientId(),
            'client_secret' => $this->credential('client_secret'),
            ...$parameters,
        ])->throw()->json();
    }

    private function client(string $accessToken): PendingRequest
    {
        return Http::baseUrl('https://gmail.googleapis.com/gmail/v1/users/me')
            ->withToken($accessToken)->acceptJson()->timeout(8);
    }

    public function connect(User $user, string $code, string $redirect, string $verifier): void
    {
        $token = $this->googleToken([
            'code' => $code, 'redirect_uri' => $redirect, 'code_verifier' => $verifier,
            'grant_type' => 'authorization_code',
        ]);
        if (empty($token['access_token']) || empty($token['refresh_token']) ||
            array_diff([self::SEND_SCOPE, self::READ_SCOPE], explode(' ', $token['scope'] ?? ''))) {
            throw new RuntimeException('Gmail authorization was incomplete.');
        }
        $email = strtolower((string) $this->client($token['access_token'])->get('profile')->throw()->json('emailAddress'));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Google did not confirm a mailbox address.');
        }
        // MySQL upsert also matches the unique mailbox index, which could replace another user's token.
        if (DB::table(self::ACCOUNTS)->where('email', $email)->where('user_id', '!=', $user->id)->exists()) {
            throw new RuntimeException('This Gmail account is already connected.');
        }
        DB::table(self::ACCOUNTS)->updateOrInsert(['user_id' => $user->id], [
            'email' => $email, 'refresh_token' => Crypt::encryptString($token['refresh_token']),
        ]);
    }

    public function disconnect(User $user): void
    {
        $account = $this->account($user);
        if (! $account) {
            return;
        }
        try {
            $response = Http::asForm()->timeout(8)->post('https://oauth2.googleapis.com/revoke', [
                'token' => Crypt::decryptString($account->refresh_token),
            ]);
            if (! $response->successful() && $response->json('error') !== 'invalid_token') {
                throw new RuntimeException('Google did not confirm revocation.');
            }
        } catch (Throwable) {
            abort(502, 'Could not disconnect Gmail. Try again or remove Luvep in your Google Account.');
        }
        DB::table(self::ACCOUNTS)->where('user_id', $user->id)->where('refresh_token', $account->refresh_token)->delete();
    }

    private function mailbox(object $account): PendingRequest
    {
        $token = $this->googleToken([
            'refresh_token' => Crypt::decryptString($account->refresh_token), 'grant_type' => 'refresh_token',
        ]);
        return $this->client($token['access_token']);
    }

    public function eligible(Lead $lead, ?User $user = null): bool
    {
        if ($user?->role === 'sales') {
            return app(SalesCrmEmailAccess::class)->available($user, $lead);
        }

        return app(UnifiedCrmConnection::class)->allowsRecipient($lead->email);
    }

    private function tracked(Lead $lead): Builder
    {
        return DB::table(self::SENDS)->where('lead_id', $lead->id)->where('status', 'accepted')
            ->whereNotNull('gmail_thread');
    }

    public function history(Lead $lead): array
    {
        if (! $this->configured()) {
            return ['emails' => [], 'notice' => null];
        }
        $events = [];
        $notice = null;
        $sends = $this->tracked($lead)->latest()->limit(30)->get();
        foreach ($sends->groupBy('gmail_sender') as $sender => $mailboxSends) {
            $account = DB::table(self::ACCOUNTS)->join('users', 'users.id', '=', self::ACCOUNTS.'.user_id')
                ->where(self::ACCOUNTS.'.email', $sender)->where('users.is_active', true)
                ->whereNull('users.deleted_at')->select(self::ACCOUNTS.'.*')->first();
            if (! $account) {
                continue;
            }
            try {
                $client = $this->mailbox($account);
                foreach ($mailboxSends->groupBy('gmail_thread') as $thread => $seeds) {
                    $messages = $client->get('threads/'.rawurlencode($thread), ['format' => 'full'])->throw()->json('messages');
                    $sent = $seeds->keyBy('provider_id');
                    if (! is_array($messages) || ! collect($messages)->contains(fn ($message) => $sent->has('gmail-'.($message['id'] ?? '')))) {
                        continue;
                    }
                    $start = Carbon::parse($seeds->min('created_at'))->getTimestamp() * 1000;
                    foreach ($messages as $message) {
                        $id = 'gmail-'.($message['id'] ?? '');
                        $headers = $this->headers($message);
                        if ((int) ($message['internalDate'] ?? 0) < $start ||
                            array_intersect(['DRAFT', 'TRASH', 'SPAM'], $message['labelIds'] ?? [])) {
                            continue;
                        }
                        $incoming = $this->matchesAddress($headers['from'] ?? '', $lead->email)
                            && $this->matchesAddress($headers['to'] ?? '', $sender);
                        if (! $incoming && ! $sent->has($id)) {
                            continue;
                        }
                        $events[$sender.':'.$id] = [
                            'id' => $id, 'source' => 'Gmail', 'senderKey' => 'gmail', 'mailbox' => $sender,
                            'incoming' => $incoming, 'actor' => $incoming ? null : $sent[$id]->sender_name,
                            'from' => $incoming ? $lead->email : $sender, 'to' => $incoming ? $sender : $lead->email,
                            'subject' => $headers['subject'] ?? 'Email',
                            'body' => $incoming ? $this->body($message['payload'] ?? [], (string) ($message['snippet'] ?? '')) : $sent[$id]->body,
                            'at' => Carbon::createFromTimestampMs((int) $message['internalDate'])->toISOString(),
                        ];
                    }
                }
            } catch (Throwable) {
                $notice = 'Could not refresh every Gmail thread. Check the connected mailbox and try again.';
            }
        }
        return ['emails' => array_values($events), 'notice' => $notice];
    }

    private function headers(array $message): array
    {
        return collect($message['payload']['headers'] ?? [])->mapWithKeys(
            fn (array $header) => [strtolower($header['name']) => $header['value']]
        )->all();
    }

    private function matchesAddress(string $header, string $email): bool
    {
        try {
            $addresses = Address::createArray(str_getcsv($header, ',', '"', "\\"));
            return collect($addresses)->contains(fn (Address $address) => strcasecmp($address->getAddress(), $email) === 0);
        } catch (Throwable) {
            return false;
        }
    }

    private function body(array $payload, string $fallback): string
    {
        if (($payload['mimeType'] ?? '') === 'text/plain' && empty($payload['filename']) && ! empty($payload['body']['data'])) {
            $decoded = base64_decode(strtr($payload['body']['data'], '-_', '+/'), true);
            return $decoded === false ? $fallback : mb_scrub(mb_strcut($decoded, 0, 20000), 'UTF-8');
        }
        foreach ($payload['parts'] ?? [] as $part) {
            $body = $this->body($part, '');
            if ($body !== '') {
                return $body;
            }
        }
        return $fallback;
    }

    public function send(Lead $lead, User $user, array $input): array
    {
        $account = $this->account($user);
        abort_unless($account && $this->eligible($lead, $user), 422, 'Connect Gmail and select an eligible contact.');
        if ($user->role === 'sales') {
            app(SalesCrmEmailAccess::class)->validateRecipients($lead, $input);
        }
        $to = $input['to'];
        $mode = $input['mode'] ?? 'new';
        abort_if($mode === 'forward' || strcasecmp($to, $lead->email) !== 0, 422, 'Gmail can send to the selected contact only.');
        $copies = ! app(UnifiedCrmConnection::class)->recipient() ? [] : array_filter(array_map('trim', explode(',', strtolower((string) config('services.ghl.crm_test_copies')))));
        $recipients = array_map('strtolower', [$to, ...($input['cc'] ?? []), ...($input['bcc'] ?? [])]);
        abort_if(array_diff($recipients, [strtolower($lead->email), ...$copies]) ||
            count(array_unique($recipients)) !== count($recipients), 422, 'Use distinct authorized addresses across To, CC and BCC.');

        $signature = ! empty($input['includeSignature']) ? CrmEmailSignature::render($user) : null;
        $body = $input['body'].(! empty($signature['text']) ? "\n\n".$signature['text'] : '');
        $mail = (new Email())->from($account->email)->to($to)->subject($input['subject'])->text($body);
        if (! empty($signature['html'])) {
            $mail->html(nl2br(e($input['body']), false).'<br><br>'.$signature['html']);
        }
        foreach ($input['cc'] ?? [] as $address) {
            $mail->addCc($address);
        }
        foreach ($input['bcc'] ?? [] as $address) {
            $mail->addBcc($address);
        }

        try {
            $client = $this->mailbox($account);
            $thread = $mode === 'reply' ? $this->prepareReply($client, $lead, $account->email, $mail, $input['originalId']) : null;
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            throw $exception;
        } catch (Throwable) {
            abort(502, 'Gmail could not verify the mailbox or original email. Nothing was sent.');
        }
        $id = $input['requestId'];
        abort_unless(DB::table(self::SENDS)->insertOrIgnore([
            'id' => $id, 'lead_id' => $lead->id, 'user_id' => $user->id, 'sender_name' => $user->name,
            'recipient' => $to, 'subject' => $mail->getSubject(), 'body' => $body, 'gmail_sender' => $account->email,
            'created_at' => now(), 'updated_at' => now(), 'status' => 'pending',
        ]), 409, 'This send was already attempted. Check its Gmail conversation before trying again.');

        try {
            // Gmail needs Bcc as input to deliver it privately. Symfony removes it from transport output.
            $raw = ($mail->getHeaders()->get('Bcc')?->toString() ?? '').$mail->toString();
            $sent = $client->post('messages/send', array_filter([
                'raw' => rtrim(strtr(base64_encode($raw), '+/', '-_'), '='), 'threadId' => $thread,
            ]))->throw()->json();
            if (empty($sent['id']) || empty($sent['threadId']) || ($thread && $sent['threadId'] !== $thread)) {
                throw new RuntimeException('Gmail did not confirm the send in the expected thread.');
            }
            $providerId = 'gmail-'.$sent['id'];
            DB::table(self::SENDS)->where('id', $id)->update([
                'status' => 'accepted', 'provider_id' => $providerId, 'gmail_thread' => $sent['threadId'], 'updated_at' => now(),
            ]);
        } catch (Throwable) {
            DB::table(self::SENDS)->where('id', $id)->update(['status' => 'needs_review']);
            abort(502, 'Gmail did not confirm the send. Check Gmail before trying again.');
        }

        return [
            'id' => $providerId, 'at' => now()->toISOString(), 'incoming' => false, 'from' => $account->email,
            'mailbox' => $account->email, 'to' => $to, 'subject' => $mail->getSubject(), 'body' => $body,
            'actor' => $user->name, 'source' => 'Gmail', 'senderKey' => 'gmail',
        ];
    }

    private function prepareReply(PendingRequest $client, Lead $lead, string $sender, Email $mail, string $id): string
    {
        abort_unless(str_starts_with($id, 'gmail-'), 422, 'Start a new email to switch senders.');
        $original = $client->get('messages/'.rawurlencode(substr($id, 6)), [
            'format' => 'metadata', 'metadataHeaders' => ['From', 'To', 'Message-ID', 'Subject'],
        ])->throw()->json();
        $headers = $this->headers($original);
        $thread = $original['threadId'] ?? null;
        abort_unless($thread && $this->tracked($lead)->where('gmail_sender', $sender)->where('gmail_thread', $thread)->exists()
            && ! empty($headers['message-id']) && ! empty($headers['subject'])
            && ($this->matchesAddress($headers['from'] ?? '', $lead->email) || $this->matchesAddress($headers['to'] ?? '', $lead->email)),
            422, 'This email does not belong to this contact and Gmail mailbox.');
        $mail->subject($headers['subject']);
        $messageId = trim($headers['message-id'], '<>');
        $mail->getHeaders()->addIdHeader('In-Reply-To', $messageId);
        $mail->getHeaders()->addIdHeader('References', $messageId);
        return $thread;
    }
}
