<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UnifiedCrmUnassignedLeadTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_can_add_a_lead_without_a_social_thread_or_service_assignment(): void
    {
        $this->app['env'] = 'local';
        Http::preventStrayRequests();
        $this->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $this->actingAs($admin);

        $url = '/portal/unified-crm/unassigned-leads';
        $payload = ['firstName' => 'Website', 'lastName' => 'Lead', 'source' => 'registration', 'email' => 'New@Example.com'];
        $stateBefore = DB::table('unified_crm_preview_state')->where('id', 1)->value('payload');
        $result = $this->postJson($url, $payload)->assertCreated()
            ->assertJsonPath('contact.source', 'registration')
            ->assertJsonPath('contact.details.email', 'new@example.com')
            ->assertJsonPath('activity.title', 'Lead created');
        $id = $result->json('contact.dbId');
        $lead = Lead::findOrFail($id);
        $this->assertSame('New Leads', $lead->stage);
        $this->assertSame(0, count((array) $result->json('contact.work')));
        $this->assertSame($stateBefore, DB::table('unified_crm_preview_state')->where('id', 1)->value('payload'));
        $this->getJson('/portal/unified-crm/data')->assertOk()->assertJsonPath('leadActivity.'.$id.'.0.title', 'Lead created');

        $this->postJson($url, ['firstName' => 'Duplicate'] + $payload)->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson($url, ['firstName' => 'Phone', 'source' => 'phone-inquiry', 'phone' => '+64 21 555 0123'])
            ->assertCreated()->assertJsonPath('contact.details.phone', '+64 21 555 0123');
        $this->postJson($url, ['firstName' => 'Duplicate phone', 'source' => 'referral', 'whatsapp' => '0064215550123'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson($url, ['firstName' => 'No contact details', 'source' => 'walk-in'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertSame(2, Lead::count());

        $this->actingAs(User::factory()->create(['role' => 'sales', 'is_active' => true]))
            ->postJson($url, $payload)->assertForbidden();
    }
}
