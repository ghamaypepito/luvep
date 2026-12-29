<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\Ghl\GhlConnection;
use App\Services\Ghl\UnifiedCrmConnection;
use App\Services\Ghl\UnifiedCrmEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class UnifiedCrmEmailAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_business_sender_is_personal_and_cannot_replace_the_workspace_default(): void
    {
        $this->app['env'] = 'local';
        Setting::set('unified_crm_ghl.sender', 'hello@mail.luvep.com');
        $first = User::factory()->create(['email' => 'clyteroll@pxlcode.net']);
        $second = User::factory()->create(['email' => 'clyteroll@example.com']);
        $connection = app(UnifiedCrmConnection::class);

        $connection->assignStaffSender($first);
        $connection->assignStaffSender($second);

        $this->assertSame('clyteroll@mail.luvep.com', $connection->sender($first));
        $this->assertSame('clyteroll.staff-'.$second->id.'@mail.luvep.com', $connection->sender($second));
        $this->assertSame('hello@mail.luvep.com', $connection->sender());
    }

    public function test_signature_is_personal_and_cannot_override_shared_sender(): void
    {
        Http::preventStrayRequests();
        $this->app['env'] = 'local';
        $this->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $first = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $other = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        Setting::set('unified_crm_ghl.sender', 'office@example.com');
        $url = '/portal/unified-crm/email-account';
        $preferences = ['signature' => "Regards,\nTest", 'newMail' => true, 'replies' => false];
        $this->actingAs($first)->postJson($url, $preferences + ['sender' => 'changed@example.com', 'user_id' => $other->id])
            ->assertOk()->assertJson($preferences + ['sender' => 'office@example.com']);
        $this->assertNull(Setting::get('unified_crm_email.user.'.$other->id));
        $this->actingAs($other)->postJson($url, ['signature' => 'Other'] + $preferences)->assertOk();
        $this->assertSame($preferences['signature'], Setting::get('unified_crm_email.user.'.$first->id)['signature']);
        $this->postJson($url, ['signature' => str_repeat('a', 1501)] + $preferences)->assertUnprocessable();
        $this->postJson($url, ['signature' => ''] + $preferences)->assertOk()->assertJsonPath('signature', '');
    }

    public function test_rich_signature_is_saved_and_rendered_as_escaped_email_html(): void
    {
        Http::preventStrayRequests();
        $this->app['env'] = 'local';
        $this->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $url = '/portal/unified-crm/email-account';
        $line = ['text' => '<Team>', 'bold' => true, 'italic' => true, 'underline' => true, 'url' => 'https://luvep.com'];
        $logo = 'https://luvep.com/images/luvep-hr-logo.png';
        $prefs = ['signatureLines' => [$line], 'logoUrl' => $logo, 'logoAlt' => 'Luvep', 'newMail' => true, 'replies' => false];

        $this->actingAs($user)->postJson($url, $prefs)->assertOk()->assertJsonPath('signatureLines.0.text', '<Team>');
        $rendered = \App\Services\Ghl\CrmEmailSignature::render($user);
        $this->assertStringContainsString('<a href="https://luvep.com"><u><i><b>&lt;Team&gt;</b></i></u></a>', $rendered['html']);
        $this->assertStringContainsString('<img src="'.$logo.'" alt="Luvep"', $rendered['html']);
        $this->postJson($url, ['logoUrl' => 'http://luvep.com/logo.png'] + $prefs)->assertUnprocessable();
        $this->postJson($url, ['signatureLines' => [['url' => 'javascript:alert(1)'] + $line]] + $prefs)->assertUnprocessable();
    }

    public function test_email_activity_includes_short_plain_text_previews(): void
    {
        $connection = $this->partialMock(UnifiedCrmConnection::class);
        $connection->shouldReceive('token')->andReturn('test-token');
        $people = [
            ['dbId' => 101, 'details' => ['email' => 'staff-test@example.test']],
            ['dbId' => 102, 'details' => ['email' => 'external-test@example.test']],
        ];
        $local = [
            'lead_id' => 101, 'user_id' => 1, 'sender_name' => 'Example Staff', 'recipient' => 'staff-test@example.test',
            'subject' => 'Next steps', 'body' => str_repeat('Requested information. ', 30),
            'created_at' => '2026-12-20 10:00:00',
        ];
        DB::table('unified_crm_email_sends')->insert([
            ['id' => Str::uuid()->toString(), 'status' => 'accepted'] + $local,
            ['id' => Str::uuid()->toString(), 'status' => 'failed', 'subject' => 'Failed send', 'created_at' => '2026-12-21 10:00:00'] + $local,
        ]);
        Http::preventStrayRequests();
        Http::fake(['*/conversations/search*' => Http::response(['conversations' => [[
            'locationId' => GhlConnection::LOCATION, 'lastMessageType' => 'TYPE_EMAIL',
            'lastMessageDirection' => 'inbound', 'lastMessageDate' => 1797854400000,
            'email' => 'external-test@example.test',
            'lastMessageBody' => '<style>p{color:red}</style><p>Thanks &amp; confirmed.</p><p>See you soon.</p>',
        ]]])]);

        $activity = app(UnifiedCrmEmail::class)->activitySummaries($people);
        $this->assertSame('Next steps', $activity[101]['subject']);
        $this->assertSame('Example Staff', $activity[101]['actor']);
        $this->assertLessThanOrEqual(241, mb_strlen($activity[101]['excerpt']));
        $this->assertSame('Thanks & confirmed. See you soon.', $activity[102]['excerpt']);
        $this->assertSame('external-test@example.test', $activity[102]['contact']);
        $this->assertTrue($activity[102]['incoming']);
    }

    public function test_link_verifies_exact_staff_email_and_only_writes_locally(): void
    {
        $this->app['env'] = 'local';
        $this->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true, 'email' => 'staff@example.com']);
        $connection = $this->partialMock(\App\Services\Ghl\UnifiedCrmConnection::class);
        $connection->shouldReceive('staffToken')->andReturn('test-token');
        $connection->shouldReceive('token')->andReturn('test-messaging-token');
        $connection->shouldReceive('companyId')->andReturn('test-company');
        $location = \App\Services\Ghl\GhlConnection::LOCATION;
        $matching = ['id' => 'existing-staff', 'email' => $user->email, 'roles' => ['locationIds' => [$location]]];
        $rows = [['email' => 'another@example.com'] + $matching];
        Http::preventStrayRequests();
        Http::fake(function ($request) use (&$rows, $location) {
            $this->assertSame('GET', $request->method());
            $this->assertStringContainsString('locationId='.$location, $request->url());
            return Http::response(['users' => $rows]);
        });
        $url = '/portal/unified-crm/email-account/link';

        $this->actingAs($user)->postJson($url)->assertUnprocessable();
        $rows = [$matching, ['id' => 'duplicate'] + $matching];
        $this->postJson($url)->assertUnprocessable();
        $rows = [$matching];
        $this->postJson($url, ['email' => 'another@example.com'])->assertOk()->assertJsonPath('staffLinked', true);
        $this->assertSame('existing-staff', $connection->linkedStaffId($user));
        $this->assertNull($user->refresh()->highlevel_user_id);
        $this->assertSame('verified', $connection->checkStaffMembership($user));
        $rows = [];
        $this->assertSame('no_access', $connection->checkStaffMembership($user));
    }
}
