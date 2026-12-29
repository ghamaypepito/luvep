<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\Ghl\GhlConnection;
use App\Services\Ghl\UnifiedCrmConnection;
use App\Services\UnifiedCrmGmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class UnifiedCrmEmailSetupTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/marketing-connectors/unified-crm/import';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['env'] = 'production';
        Http::preventStrayRequests();
        Mail::fake();
        $this->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $this->actingAs(User::factory()->create(['role' => 'super_admin', 'email' => 'sam@luvep.test']));
    }

    private function package(): array
    {
        $key = $this->postJson(self::URL, ['action' => 'prepare'])->assertOk()->json('publicKey');
        $data = ['location' => GhlConnection::LOCATION, 'messages_token' => str_repeat('a', 30), 'staff_token' => str_repeat('b', 30),
            'company_id' => 'company', 'client_id' => 'example.apps.googleusercontent.com', 'client_secret' => str_repeat('c', 30)];

        return ['action' => 'apply', 'sealed' => base64_encode(sodium_crypto_box_seal(json_encode($data), base64_decode($key)))];
    }

    public function test_encrypted_setup_is_one_time_and_assigns_only_active_staff(): void
    {
        $sales = User::factory()->create(['role' => 'sales', 'email' => 'sam@example.org']);
        $external = User::factory()->create(['role' => 'lead']);
        $inactive = User::factory()->create(['role' => 'admin', 'is_active' => false]);
        Http::fake(['*/users/search*' => Http::response(['users' => []]), '*/conversations/search*' => Http::response(['conversations' => []])]);
        $payload = $this->package();
        $this->postJson(self::URL, $payload)->assertExactJson(['senders' => 2]);
        $this->postJson(self::URL, $payload)->assertUnprocessable();
        Http::assertSentCount(2);
        Mail::assertNothingOutgoing();
        $this->assertNotSame(str_repeat('c', 30), Setting::get('unified_crm_gmail.client_secret'));
        $this->assertTrue(app(UnifiedCrmGmail::class)->configured());
        $connection = app(UnifiedCrmConnection::class);
        $this->assertSame('sam@mail.luvep.com', $connection->sender(auth()->user()->refresh()));
        $this->assertSame('sam.staff-'.$sales->id.'@mail.luvep.com', $connection->sender($sales->refresh()));
        $this->assertFalse((bool) $sales->highlevel_access);
        $this->assertNull($external->refresh()->highlevel_sender_email);
        $this->assertSame('', $connection->sender($inactive->refresh()));
        $inactive->update(['is_active' => true]);
        $this->assertNotEmpty($connection->sender($inactive));
        $new = User::factory()->create(['role' => 'education', 'email' => 'hello@example.org']);
        $this->assertSame('staff-'.$new->id.'@mail.luvep.com', $connection->sender($new));
        $staff = User::create(['role' => 'admin', 'name' => 'Alex', 'email' => 'alex@example.com', 'password' => 'test-fixture-password']);
        $this->assertSame('alex@mail.luvep.com', $connection->sender($staff->refresh()));
        $this->actingAs($sales)->get('/portal/staff-email')->assertOk()->assertSee('Connect Gmail')->assertSee($sales->highlevel_sender_email);
        $this->getJson('/portal/unified-crm/data')->assertForbidden();
        $this->postJson(self::URL, ['action' => 'prepare'])->assertForbidden();
        $redirect = $this->get('/portal/unified-crm/gmail/connect')->assertRedirect()->headers->get('Location');
        parse_str(parse_url($redirect, PHP_URL_QUERY), $query);
        $this->assertSame('https://luvep.com/portal/unified-crm/gmail/callback', $query['redirect_uri']);
        $this->actingAs($external)->get('/portal/staff-email')->assertForbidden();
        $this->get('/portal/unified-crm/gmail/connect')->assertForbidden();
    }

    public function test_failed_verification_rolls_back_all_settings(): void
    {
        Http::fake(['*' => Http::response([], 401)]);
        $this->postJson(self::URL, $this->package())->assertUnprocessable()->assertJsonPath('message', 'HighLevel messages check failed. No changes saved.');
        $this->assertDatabaseMissing('app_settings', ['key' => 'unified_crm_ghl.messages_token']);
        $this->assertDatabaseMissing('app_settings', ['key' => 'unified_crm_gmail.client_secret']);
        $this->assertNull(auth()->user()->refresh()->highlevel_sender_email);
    }

    public function test_duplicate_mailbox_cannot_replace_another_staff_members_credentials(): void
    {
        config(['services.crm_gmail.client_id' => 'client', 'services.crm_gmail.client_secret' => 'secret']);
        DB::table('unified_crm_gmail_accounts')->insert(['user_id' => auth()->id(), 'email' => 'example@gmail.com', 'refresh_token' => 'original']);
        Http::fake([
            '*/token' => Http::response(['access_token' => 'access', 'refresh_token' => 'duplicate',
                'scope' => UnifiedCrmGmail::SEND_SCOPE.' '.UnifiedCrmGmail::READ_SCOPE]),
            '*/profile' => Http::response(['emailAddress' => 'example@gmail.com']),
        ]);
        $this->actingAs(User::factory()->create(['role' => 'sales']));
        $this->get('/portal/unified-crm/gmail/connect')->assertRedirect();
        $this->get('/portal/unified-crm/gmail/callback?code=test&state='.session('crm_gmail_oauth.state'))
            ->assertRedirect('/portal/staff-email?page=account&gmail=failed');
        $this->assertSame('original', DB::table('unified_crm_gmail_accounts')->sole()->refresh_token);
    }
}
