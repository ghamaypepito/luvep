<?php

namespace App\Services\Ghl;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class UnifiedCrmInbox
{
    private const CHANNELS = ['TYPE_FACEBOOK', 'TYPE_INSTAGRAM', 'TYPE_WHATSAPP'];

    private const REPLY_TYPES = ['FB', 'IG', 'WhatsApp'];

    public function __construct(private UnifiedCrmConnection $connection) {}

    public function configured(): bool
    {
        return $this->connection->token() !== '';
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl('https://services.leadconnectorhq.com')
            ->withToken($this->connection->token())->acceptJson()->withHeaders(['Version' => 'v3'])
            ->withoutRedirecting()->connectTimeout(3)->timeout(8);
    }

    public function conversations(): array
    {
        $threads = [];
        foreach (self::CHANNELS as $index => $type) {
            $rows = $this->client()->get('/conversations/search', [
                'locationId' => GhlConnection::LOCATION, 'lastMessageType' => $type,
                'limit' => 30, 'sort' => 'desc', 'sortBy' => 'last_message_date',
            ])->throw()->json('conversations');
            if (! is_array($rows)) {
                throw new \UnexpectedValueException('Invalid HighLevel inbox response.');
            }

            foreach ($rows as $row) {
                if (empty($row['id']) || empty($row['contactId']) ||
                    ($row['locationId'] ?? null) !== GhlConnection::LOCATION ||
                    ($row['lastMessageType'] ?? null) !== $type) {
                    continue;
                }
                $threads[$row['id']] = [
                    'id' => $row['id'], 'contactId' => $row['contactId'], 'ch' => $index,
                    'name' => ($row['fullName'] ?? '') ?: ($row['contactName'] ?? 'Social inquiry'),
                    'snippet' => Str::limit(strip_tags($row['lastMessageBody'] ?? ''), 150),
                    'email' => $row['email'] ?? '', 'phone' => $row['phone'] ?? '',
                    'updatedAt' => is_numeric($row['lastMessageDate'] ?? null)
                        ? Carbon::createFromTimestampMs((int) $row['lastMessageDate'])->toISOString() : null,
                ];
            }
        }

        usort($threads, fn ($a, $b) => strcmp((string) $b['updatedAt'], (string) $a['updatedAt']));

        return $threads;
    }

    public function messages(string $id): array
    {
        $rows = $this->client()->get('/conversations/'.rawurlencode($id).'/messages', [
            'limit' => 50, 'type' => implode(',', self::CHANNELS),
        ])->throw()->json('messages.messages');
        if (! is_array($rows)) {
            throw new \UnexpectedValueException('Invalid HighLevel history response.');
        }
        $rows = array_filter($rows, fn ($row) => ($row['locationId'] ?? null) === GhlConnection::LOCATION);
        usort($rows, fn ($a, $b) => strcmp($a['dateAdded'] ?? '', $b['dateAdded'] ?? ''));

        return array_map(fn ($row) => [
            ($row['body'] ?? '') ?: (! empty($row['attachments']) ? 'Attachment in HighLevel' : ''),
            (int) (($row['direction'] ?? null) === 'outbound'),
            $row['dateAdded'] ?? null,
            'highlevel',
            $row['id'] ?? null,
        ], $rows);
    }

    public function reply(string $conversationId, string $contactId, int $channel, string $message, array $access): array
    {
        abort_unless(isset(self::REPLY_TYPES[$channel]), 404);
        try {
            $thread = $this->client()->get('/conversations/'.rawurlencode($conversationId));
        } catch (ConnectionException) {
            abort(502, 'Could not verify the HighLevel conversation. No reply was submitted.');
        }

        abort_unless($thread->successful(), 502, 'Could not verify the HighLevel conversation. No reply was submitted.');
        abort_unless($thread->json('id') === $conversationId && $thread->json('contactId') === $contactId &&
            $thread->json('locationId') === GhlConnection::LOCATION && ! $thread->json('deleted'), 404);
        abort_if($access['assignedOnly'] && $thread->json('assignedTo') !== $access['staffId'], 403,
            'This conversation is assigned to another staff member.');

        try {
            $result = $this->client()->post('/conversations/messages', [
                'type' => self::REPLY_TYPES[$channel],
                'contactId' => $contactId,
                'message' => $message,
                'autoMarkAsRead' => false,
            ]);
        } catch (ConnectionException) {
            abort(502, 'HighLevel did not confirm the reply. Check the conversation before sending again.');
        }

        abort_if($result->clientError(), 422, 'HighLevel rejected the reply. Check the channel’s permissions and reply window.');
        $messageId = $result->json('messageId');
        abort_unless($result->successful() && $result->json('conversationId') === $conversationId &&
            is_string($messageId) && $messageId !== '',
            502, 'HighLevel did not confirm the reply in this conversation. Check the conversation before sending again.');

        return [$message, 1, now()->toISOString(), 'highlevel-sent', $messageId];
    }

}
