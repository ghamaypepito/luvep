<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UnifiedCrmLeadActivityTest extends TestCase
{
    use RefreshDatabase;

    public function test_saved_edits_appear_in_shared_activity_and_rejected_saves_leave_no_history(): void
    {
        Http::preventStrayRequests();
        $this->app['env'] = 'local';
        $user = User::factory()->create(['name' => 'CRM Test Staff', 'role' => 'super_admin', 'is_active' => true]);
        $this->actingAs($user)->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');

        $lead = $this->mockLead('History');
        $otherLead = $this->mockLead('Bulk');
        $state = [
            'people' => [
                $lead->id => ['stage' => 'Qualified', 'customFieldValues' => ['english.topics' => ['Writing', 'Speaking']]],
                $otherLead->id => ['stage' => 'Qualified'],
            ],
            'customContactFields' => [2 => [['key' => 'english.topics', 'label' => 'Topics']]],
        ];
        $payload = [
            'revision' => DB::table('unified_crm_preview_state')->value('revision'),
            'changes' => [[
                'id' => $lead->id,
                'version' => hash('sha256', json_encode($lead->getAttributes(), JSON_THROW_ON_ERROR)),
                'details' => ['email' => 'updated@example.test', 'phone' => '+64210001234'],
                'work' => [2 => 1],
                'portalData' => [2 => ['score' => '74']],
            ]],
            'state' => $state,
        ];

        $saved = $this->postJson('/portal/unified-crm/data', $payload)->assertOk();
        $first = 'leadActivity.'.$lead->id.'.0';
        $second = 'leadActivity.'.$otherLead->id.'.0';
        $saved->assertJsonPath($first.'.actor', 'CRM Test Staff')
            ->assertJsonPath($second.'.changes.0.new', 'Qualified');
        $changes = collect($saved->json($first.'.changes'))->keyBy('label');
        $this->assertSame('Client', $changes['Relationship']['old']);
        $this->assertFalse($changes->has('Email'));
        $this->assertSame('history@example.test', $lead->fresh()->email);
        $this->assertSame('+64210001234', $changes['Phone']['new']);
        $this->assertSame(Lead::ENGLISH_STAGES[0], $changes['English stage']['old']);
        $this->assertSame(Lead::ENGLISH_STAGES[1], $changes['English stage']['new']);
        $this->assertSame('74.00', $changes['English · Overall score']['new']);
        $this->assertSame(['Writing', 'Speaking'], $changes['English · Topics']['new']);

        $this->postJson('/portal/unified-crm/data', $payload)->assertConflict();
        $this->postJson('/portal/unified-crm/data', [
            'revision' => $saved->json('revision'),
            'changes' => [],
            'state' => $state,
        ])->assertOk()->assertJsonPath('leadActivity', []);
        $this->assertSame(2, ActivityLog::where('action', 'lead.crm_updated')->count());

        $lead->refresh()->forceFill(['first_name' => 'Updated', 'passport_number' => 'TEST-PASSPORT'])->save();
        $this->getJson('/portal/unified-crm/data')->assertOk()
            ->assertJsonPath($first.'.changes.0', ['label' => 'First name', 'old' => 'Mock', 'new' => 'Updated'])
            ->assertJsonPath($first.'.changes.1', ['label' => 'Passport Number', 'privateValues' => true])
            ->assertJsonPath('leadActivity.'.$lead->id.'.1.id', $saved->json($first.'.id'))
            ->assertJsonPath($second.'.id', $saved->json($second.'.id'));
    }

    private function mockLead(string $name): Lead
    {
        $lead = new Lead(['first_name' => 'Mock', 'last_name' => $name, 'email' => strtolower($name).'@example.test']);
        $lead->forceFill(['is_english_student' => true, 'english_stage' => Lead::ENGLISH_STAGES[0]])->saveQuietly();

        return $lead->refresh();
    }
}
