<?php

namespace App\EpAgent;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class RunService
{
    public function __construct(private ConversationService $conversations) {}

    public function create(User $user, int $conversationId, string $idempotencyKey, ?int $messageId = null): object
    {
        abort_unless((bool) preg_match('/^[A-Za-z0-9:_-]{1,128}$/D', $idempotencyKey), 422, 'ep_invalid_key');

        if ($messageId !== null) {
            app(Pilot::class)->requireUser($user);
            $idempotencyKey = 'guide:'.$messageId;
        } else {
            abort_if(preg_match('/^(guide|explain):/i', $idempotencyKey), 422);
        }

        return DB::transaction(function () use ($user, $conversationId, $idempotencyKey, $messageId) {
            // Serialize keys per actor, including concurrent requests for different conversations.
            $actor = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            Conversation::where('user_id', $user->id)->whereKey($conversationId)->lockForUpdate()->firstOrFail();
            $conversation = $this->conversations->read($user, $conversationId);
            abort_if($conversation->archived_at, 409, 'ep_archived');
            $existing = DB::table('ep_runs')->where('actor_id', $user->id)->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                abort_unless((int) $existing->conversation_id === $conversationId, 409, 'ep_key_conflict');

                return $this->publicRun($existing->id);
            }
            if ($messageId !== null) {
                $question = DB::table('ep_messages')->where('conversation_id', $conversationId)->latest('id')->first();
                abort_unless($question && (int) $question->id === $messageId && $question->role === 'user', 409);
                $guide = new PortalGuide($actor, $conversation);
                DB::table('ep_messages')->insert([
                    'conversation_id' => $conversationId, 'role' => 'guide',
                    'content' => $guide->lookup($question->content), 'created_at' => now(),
                ]);
                $conversation->touch();
            }
            $id = DB::table('ep_runs')->insertGetId([
                'actor_id' => $user->id, 'conversation_id' => $conversationId, 'idempotency_key' => $idempotencyKey,
                'portal' => $conversation->portal, 'state' => $messageId ? 'succeeded' : 'blocked',
                'reason' => $messageId ? null : 'provider_not_activated',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('ep_events')->insert(['actor_id' => $user->id, 'conversation_id' => $conversationId,
                'run_id' => $id, 'type' => $messageId ? 'guide_answered' : 'run_blocked', 'created_at' => now()]);

            return $this->publicRun($id);
        }, 3);
    }

    private function publicRun(int $id): object
    {
        return DB::table('ep_runs')->where('id', $id)->first(['id', 'state', 'reason', 'created_at']);
    }
}
