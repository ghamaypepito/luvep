<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\User;
use App\Services\UnifiedCrmGmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class UnifiedCrmGmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_gmail_send_and_reply_appear_on_the_same_contact_without_importing_other_mail(): void
    {
        $this->app['env'] = 'local';
        config([
            'services.crm_gmail.client_id' => 'oauth-client',
            'services.crm_gmail.client_secret' => 'fixture-secret',
            'services.ghl.crm_test_recipient' => 'contact@example.com',
            'services.ghl.crm_test_copies' => 'bcc@example.com',
        ]);
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $lead = new Lead(['first_name' => 'Test', 'last_name' => 'Contact', 'email' => 'contact@example.com']);
        $lead->saveQuietly();
        $this->actingAs($user)->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');

        $message = fn ($id, $from, $to, $body) => [
            'id' => $id, 'threadId' => 'thread01', 'internalDate' => (string) now()->getTimestampMs(),
            'payload' => [
                'mimeType' => 'text/plain', 'body' => ['data' => rtrim(strtr(base64_encode($body), '+/', '-_'), '=')],
                'headers' => [
                    ['name' => 'From', 'value' => $from], ['name' => 'To', 'value' => $to],
                    ['name' => 'Subject', 'value' => 'Gmail test'], ['name' => 'Message-ID', 'value' => '<message@example.com>'],
                ],
            ],
        ];
        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'fake-access', 'refresh_token' => 'fake-refresh',
                'scope' => UnifiedCrmGmail::SEND_SCOPE.' '.UnifiedCrmGmail::READ_SCOPE,
            ]),
            'gmail.googleapis.com/gmail/v1/users/me/profile' => Http::response(['emailAddress' => 'staff@example.com']),
            'gmail.googleapis.com/gmail/v1/users/me/messages/send' => function (Request $request) {
                $raw = base64_decode(strtr($request['raw'], '-_', '+/'));
                $this->assertStringContainsString('From: staff@example.com', $raw);
                if (! empty($request->data()['threadId'])) {
                    $this->assertSame('thread01', $request['threadId']);
                    $this->assertStringContainsString('In-Reply-To: <message@example.com>', $raw);
                    return Http::response(['id' => 'sent03', 'threadId' => 'thread01']);
                }
                $this->assertStringContainsString('Bcc: bcc@example.com', $raw);
                return Http::response(['id' => 'sent01', 'threadId' => 'thread01']);
            },
            'gmail.googleapis.com/gmail/v1/users/me/threads/thread01*' => Http::response(['messages' => [
                $message('sent01', 'staff@example.com', 'contact@example.com', 'First message'),
                $message('in02', 'Test Contact <contact@example.com>', 'staff@example.com', 'Reply from Gmail'),
                $message('excluded', 'unrelated@example.com', 'staff@example.com', 'Private mail'),
            ]]),
            'gmail.googleapis.com/gmail/v1/users/me/messages/in02*' => Http::response(
                $message('in02', 'contact@example.com', 'staff@example.com', 'Reply from Gmail')
            ),
        ]);

        $root = '/portal/unified-crm';
        $connect = $this->get($root.'/gmail/connect')->assertRedirect();
        parse_str(parse_url($connect->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->get($root.'/gmail/callback?'.http_build_query(['state' => $query['state'], 'code' => 'code']))
            ->assertRedirect(route('portal.unified-crm', ['page' => 'account']).'&gmail=connected');
        $this->assertNotSame('fake-refresh', DB::table('unified_crm_gmail_accounts')->value('refresh_token'));

        $endpoint = $root.'/contacts/'.$lead->id.'/emails';
        $draft = [
            'requestId' => Str::uuid()->toString(), 'senderKey' => 'gmail', 'to' => $lead->email,
            'subject' => 'Gmail test', 'body' => 'First message', 'bcc' => ['bcc@example.com'],
        ];
        $this->postJson($endpoint, $draft)->assertOk()->assertJsonPath('id', 'gmail-sent01')
            ->assertJsonPath('from', 'staff@example.com');
        $this->postJson($endpoint, $draft)->assertConflict();

        $this->getJson($endpoint)->assertOk()->assertJsonPath('canSendGmail', true)->assertJsonFragment([
            'id' => 'gmail-in02', 'source' => 'Gmail', 'incoming' => true, 'body' => 'Reply from Gmail',
        ])->assertJsonMissing(['id' => 'gmail-excluded']);

        $this->postJson($endpoint, [
            'requestId' => Str::uuid()->toString(), 'mode' => 'reply', 'originalId' => 'gmail-in02',
        ] + $draft)->assertOk()->assertJsonPath('id', 'gmail-sent03');

        $other = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($other)->postJson($endpoint, ['requestId' => Str::uuid()->toString()] + $draft)->assertUnprocessable();
    }
}
