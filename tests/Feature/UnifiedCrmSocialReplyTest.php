<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Ghl\GhlConnection;
use App\Services\Ghl\UnifiedCrmConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class UnifiedCrmSocialReplyTest extends TestCase
{
    use RefreshDatabase;

    public function test_reply_rechecks_staff_and_conversation_permissions_before_sending(): void
    {
        $this->app['env'] = 'local';
        $staff = User::factory()->create(['role' => 'super_admin', 'is_active' => true, 'email' => 'staff@example.test']);
        $this->actingAs($staff)->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');

        $connection = $this->partialMock(UnifiedCrmConnection::class);
        $connection->shouldReceive('token')->andReturn('test-messaging-token');
        $connection->shouldReceive('staffToken')->andReturn('test-staff-token');
        $connection->shouldReceive('companyId')->andReturn('test-company');

        $location = GhlConnection::LOCATION;
        $key = str_repeat('b', 64);
        Cache::put("unified-crm-conversation:{$staff->id}:{$key}", ['thread-test', 'contact-test', 'Test contact', 0], 3600);
        $member = [
            'id' => 'staff-test', 'email' => $staff->email, 'roles' => ['locationIds' => [$location]],
            'permissions' => ['conversationsEnabled' => true, 'assignedDataOnly' => true],
        ];
        $members = [$member];
        $assignment = 'someone-else';
        $down = false;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$members, &$assignment, &$down, $location) {
            return match (parse_url($request->url(), PHP_URL_PATH)) {
                '/users/search' => $down ? Http::response([], 503) : Http::response(['users' => $members]),
                '/conversations/thread-test' => Http::response([
                    'id' => 'thread-test', 'contactId' => 'contact-test', 'locationId' => $location, 'assignedTo' => $assignment,
                ]),
                '/conversations/messages' => Http::response(['messageId' => 'message-test', 'conversationId' => 'thread-test'], 201),
                default => throw new \LogicException('Unexpected test request'),
            };
        });

        $url = "/portal/unified-crm/messages/{$key}/reply";
        $reply = ['message' => 'Test reply', 'requestId' => Str::uuid()->toString()];
        $this->postJson($url, $reply)->assertForbidden()->assertJsonPath('status', 'not_linked');
        Http::assertNothingSent();

        $this->postJson('/portal/unified-crm/email-account/link')->assertOk();
        $this->getJson('/portal/unified-crm/reply-access')->assertOk()->assertJsonPath('status', 'verified');
        $this->postJson($url, $reply)->assertForbidden();
        $members[0]['permissions']['conversationsEnabled'] = false;
        $this->postJson($url, ['requestId' => Str::uuid()->toString()] + $reply)->assertForbidden()
            ->assertJsonPath('status', 'conversations_disabled');
        $down = true;
        $this->postJson($url, ['requestId' => Str::uuid()->toString()] + $reply)->assertServiceUnavailable()
            ->assertJsonPath('status', 'unverified');
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');

        $down = false;
        $members = [$member];
        $assignment = 'staff-test';
        $valid = ['requestId' => Str::uuid()->toString()] + $reply;
        $this->postJson($url, $valid + ['contactId' => 'incorrect-contact', 'type' => 'SMS'])
            ->assertCreated()->assertJsonPath('message.4', 'message-test');
        $this->postJson($url, $valid)->assertConflict();
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->data() === [
            'type' => 'FB', 'contactId' => 'contact-test', 'message' => 'Test reply', 'autoMarkAsRead' => false,
        ]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'crm.social_reply_sent', 'user_id' => $staff->id]);

        $members = [];
        $this->postJson($url, ['requestId' => Str::uuid()->toString()] + $reply)->assertForbidden()
            ->assertJsonPath('status', 'no_access');
        $members = [$member];
        DB::table('unified_crm_preview_state')->where('id', 1)->update(['payload' => json_encode([
            'threads' => [$key => ['routes' => ['0']]],
        ])]);
        $this->postJson($url, ['requestId' => Str::uuid()->toString()] + $reply)->assertForbidden();

        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
        $this->app['env'] = 'production';
        config(['services.unified_crm.enabled' => false]);
        $this->postJson($url, ['requestId' => Str::uuid()->toString()] + $reply)->assertNotFound();
    }
}
