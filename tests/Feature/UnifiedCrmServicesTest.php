<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UnifiedCrmServicesTest extends TestCase
{
    use RefreshDatabase;

    public function test_service_removal_keeps_stage_and_reassignment_restores_it(): void
    {
        Http::preventStrayRequests();
        $this->app['env'] = 'local';
        $this->actingAs(User::factory()->create(['role' => 'super_admin', 'is_active' => true]))
            ->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $stage = Lead::ENGLISH_STAGES[1];
        $lead = new Lead(['first_name' => 'Test', 'last_name' => 'Service']);
        $lead->forceFill([
            'is_english_student' => true,
            'english_stage' => $stage,
            'education_stage' => Lead::EDUCATION_STAGES_IMMIGRATION[0],
        ])->saveQuietly();

        $save = function (array $work) use ($lead) {
            $lead->refresh();
            return $this->postJson('/portal/unified-crm/data', [
                'revision' => DB::table('unified_crm_preview_state')->value('revision'),
                'changes' => [[
                    'id' => $lead->id,
                    'version' => hash('sha256', json_encode($lead->getAttributes(), JSON_THROW_ON_ERROR)),
                    'work' => $work,
                ]],
                'state' => ['people' => []],
            ]);
        };

        $removal = $save([2 => null])->assertOk()
            ->assertJsonPath('changed.0.serviceDefaults.2', 1)
            ->assertJsonMissingPath('changed.0.work.2');
        $changes = collect($removal->json("leadActivity.{$lead->id}.0.changes"))->keyBy('label');
        $this->assertSame(['Immigration', 'English'], $changes['Services']['old']);
        $this->assertSame(['Immigration'], $changes['Services']['new']);
        $this->assertSame($stage, $changes['English stage']['old']);
        $this->assertNull($changes['English stage']['new']);
        $this->getJson('/portal/unified-crm/data')->assertOk()
            ->assertJsonPath("leadActivity.{$lead->id}.0.id", $removal->json("leadActivity.{$lead->id}.0.id"));
        $this->assertFalse((bool) $lead->refresh()->is_english_student);
        $this->assertSame($stage, $lead->english_stage);

        $save([2 => 1])->assertOk()->assertJsonPath('changed.0.work.2', 1);
        $this->assertTrue((bool) $lead->refresh()->is_english_student);
        $save([1 => null])->assertUnprocessable();
    }

    public function test_accommodation_stages_survive_unrelated_preview_saves(): void
    {
        Http::preventStrayRequests();
        $this->app['env'] = 'local';
        $this->actingAs(User::factory()->create(['role' => 'super_admin', 'is_active' => true]))
            ->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $lead = new Lead(['first_name' => 'Test', 'last_name' => 'Accommodation']);
        $lead->forceFill(['is_accommodation_client' => true])->saveQuietly();
        $lead->refresh();
        $payload = [
            'revision' => DB::table('unified_crm_preview_state')->value('revision'),
            'changes' => [[
                'id' => $lead->id,
                'version' => hash('sha256', json_encode($lead->getAttributes(), JSON_THROW_ON_ERROR)),
                'work' => [3 => 2],
            ]],
            'state' => ['people' => []],
        ];

        $result = $this->postJson('/portal/unified-crm/data', $payload)
            ->assertOk()->assertJsonPath('changed.0.work.3', 2);
        $this->postJson('/portal/unified-crm/data', [
            'revision' => $result->json('revision'),
            'changes' => [],
            'state' => ['people' => []],
        ])->assertOk();

        $state = json_decode(DB::table('unified_crm_preview_state')->value('payload'), true);
        $this->assertSame(2, $state['accommodationStages'][$lead->id]);
    }
}
