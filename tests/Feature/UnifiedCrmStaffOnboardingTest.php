<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Setting;
use App\Models\User;
use App\Services\Ghl\GhlConnection;
use App\Services\Ghl\UnifiedCrmConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class UnifiedCrmStaffOnboardingTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_form_creates_or_links_and_uses_the_personal_sender_by_default(): void
    {
        $this->app['env'] = 'local';
        Http::preventStrayRequests();
        $this->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        Setting::set('unified_crm_ghl.sender', 'hello@mail.luvep.com');
        $this->partialMock(UnifiedCrmConnection::class, function ($mock) {
            $mock->shouldReceive('staffToken')->andReturn('staff-fixture');
            $mock->shouldReceive('companyId')->andReturn('company-fixture');
            $mock->shouldReceive('token')->andReturn('email-fixture');
            $mock->shouldReceive('recipient')->andReturn('recipient@example.com');
        });
        $admin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN, 'is_active' => true]);
        $profile = fn (string $id, string $email) => [
            'id' => $id, 'email' => $email, 'companyId' => 'company-fixture',
            'roles' => ['type' => 'account', 'role' => 'user', 'locationIds' => [GhlConnection::LOCATION]],
        ];
        $created = null;
        $sent = null;
        Http::fake([
            '*/users/search*' => function (Request $request) use ($profile) {
                parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
                return Http::response(['users' => $query['query'] === 'existing@example.com'
                    ? [$profile('ghl-existing', 'existing@example.com')] : []]);
            },
            '*/users/' => function (Request $request) use (&$created) {
                $created = array_intersect_key($request->data(), array_flip(['email', 'locationIds', 'role']));
                return Http::response(['id' => 'ghl-created'], 201);
            },
            '*/users/ghl-created' => Http::response($profile('ghl-created', 'new@example.com')),
            '*/users/ghl-existing' => Http::response($profile('ghl-existing', 'existing@example.com')),
            '*/contacts/lookup*' => Http::response(['contacts' => [['id' => 'contact1', 'email' => 'recipient@example.com', 'locationId' => GhlConnection::LOCATION]]]),
            '*/conversations/messages' => function (Request $request) use (&$sent) {
                $sent = $request['emailFrom'];
                return Http::response(['emailMessageId' => 'sent-test'], 201);
            },
        ]);

        foreach (['new' => 'ghl-created', 'existing' => 'ghl-existing', 'optout' => null] as $name => $id) {
            $email = $name.'@example.com';
            $this->actingAs($admin)->post('/admin/users', [
                'name' => ucfirst($name).' Staff', 'email' => $email,
                'role' => User::ROLE_ADMIN, 'password' => Str::password(32),
                ...($name === 'optout' ? ['highlevel_access' => false] : []),
            ])->assertRedirect()->assertSessionHasNoErrors();
            $staff = User::where('email', $email)->firstOrFail();
            $this->assertSame($id, $staff->highlevel_user_id);
            $this->assertSame($id ? $name.'@mail.luvep.com' : null, $staff->highlevel_sender_email);

            if ($id) {
                $this->assertSame('active', $staff->highlevel_sync_status);
                $this->actingAs($staff)->postJson('/portal/unified-crm/email-account', ['signature' => '', 'newMail' => true, 'replies' => false])
                    ->assertOk()->assertJsonPath('sender', $name.'@mail.luvep.com')->assertJsonPath('staffSender', true);
            }
        }
        $this->assertSame([
            'email' => 'new@example.com', 'role' => 'user', 'locationIds' => [GhlConnection::LOCATION],
        ], $created);
        $lead = new Lead(['first_name' => 'Test', 'last_name' => 'Recipient', 'email' => 'recipient@example.com']);
        $lead->saveQuietly();
        $this->actingAs(User::where('email', 'new@example.com')->firstOrFail())
            ->postJson('/portal/unified-crm/contacts/'.$lead->id.'/emails', [
                'requestId' => Str::uuid()->toString(), 'to' => $lead->email, 'subject' => 'Sender test', 'body' => 'Test',
            ])->assertOk();
        $this->assertSame('new@mail.luvep.com', $sent);
        Http::assertSentCount(7);
    }
}
