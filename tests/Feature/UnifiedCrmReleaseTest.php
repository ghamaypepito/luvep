<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Setting;
use App\Models\User;
use App\Services\Ghl\GhlConnection;
use App\Services\Ghl\UnifiedCrmConnection;
use App\Services\UnifiedCrmGmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class UnifiedCrmReleaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['env'] = 'production';
        Http::preventStrayRequests();
        Mail::fake();
        $this->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
    }

    public function test_release_is_authenticated_connected_and_can_be_disabled(): void
    {
        $root = '/portal/unified-crm/';
        $this->get($root.'education/contacts?mode=demo')->assertOk()->assertSee('data-mode="connected"', false);
        $this->getJson($root.'data')->assertOk()->assertJsonCount(0, 'people');
        $this->getJson($root.'tasks/today?timezone=Asia%2FManila')->assertOk();
        config(['services.unified_crm.enabled' => false]);
        $this->get($root.'education/contacts')->assertNotFound();
        $this->getJson($root.'data')->assertNotFound();
        config(['services.unified_crm.enabled' => true]);
        $this->actingAs(User::factory()->create(['role' => 'sales', 'is_active' => true]));
        $this->getJson($root.'data')->assertForbidden();
        Mail::assertNothingOutgoing();
    }

    public function test_production_send_is_bound_to_the_contact_and_provider_address(): void
    {
        $lead = new Lead(['first_name' => 'Release', 'last_name' => 'Test', 'email' => 'crm@example.test']);
        $lead->saveQuietly();
        Setting::set('unified_crm_ghl.sender', 'staff@mail.luvep.com');
        $this->partialMock(UnifiedCrmConnection::class, function ($mock) {
            $mock->shouldReceive('token')->andReturn('fake-token');
        });
        $provider = 'other@example.test';
        Http::fake(function ($request) use (&$provider) {
            if (str_contains($request->url(), '/contacts/lookup')) {
                return Http::response(['contacts' => [[
                    'id' => 'example', 'email' => $provider, 'locationId' => GhlConnection::LOCATION,
                ]]]);
            }
            $this->assertSame('https://services.leadconnectorhq.com/conversations/messages', $request->url());
            $this->assertSame('crm@example.test', $request['emailTo']);
            return Http::response(['emailMessageId' => 'fakeMessage']);
        });
        $url = '/portal/unified-crm/contacts/'.$lead->id.'/emails';
        $data = ['requestId' => (string) Str::uuid(), 'subject' => 'Test', 'body' => 'Test', 'to' => $lead->email];
        $this->postJson($url, $data)->assertUnprocessable();
        $provider = $lead->email;
        $this->postJson($url, ['to' => 'other@example.test'] + $data)->assertUnprocessable();
        $this->postJson($url, ['cc' => ['other@example.test']] + $data)->assertUnprocessable();
        $this->postJson($url, $data)->assertOk();
        $this->assertDatabaseHas('unified_crm_email_sends', ['lead_id' => $lead->id, 'status' => 'accepted']);
        $this->assertTrue(app(UnifiedCrmGmail::class)->eligible($lead));
        Setting::set('unified_crm_ghl.recipient', 'restricted@example.test');
        $this->assertFalse(app(UnifiedCrmGmail::class)->eligible($lead));
        $this->postJson($url, $data)->assertUnprocessable();
        Mail::assertNothingOutgoing();
    }
}
