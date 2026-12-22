<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Lead;
use App\Models\Program;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UnifiedCrmEducationPathwayTest extends TestCase
{
    use RefreshDatabase;

    public function test_sidebar_saves_catalog_programs_and_education_stages_with_old_and_new_activity(): void
    {
        $this->app['env'] = 'local';
        Http::preventStrayRequests();
        $this->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $editor = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $this->actingAs($editor);

        $program = fn ($title, $school, $status = 'published') => Program::create([
            'title' => $title, 'institution' => $school, 'level' => 7, 'category' => 'bachelors', 'status' => $status,
        ]);
        $clientChoice = $program('Nursing', 'Harbour College');
        $next = $program('Applied Management', 'Summit Polytechnic');
        $draft = $program('Unpublished option', 'Summit Polytechnic', 'draft');

        $lead = new Lead(['first_name' => 'Test', 'last_name' => 'Student']);
        $chosenAt = now()->subDay()->startOfSecond();
        $lead->forceFill([
            'preferred_course' => 'Previous course', 'student_school' => 'Harbour College',
            'preferred_intake' => '2027-02-01', 'education_stage' => 'Proposal Sent', 'is_student' => true,
            'preferred_program_id' => $clientChoice->id, 'preferred_program_chosen_at' => $chosenAt,
            'proposed_program_ids' => [$clientChoice->id],
        ])->saveQuietly();
        $path = '/portal/unified-crm/contacts/'.$lead->id.'/education-pathway';
        $version = fn () => hash('sha256', json_encode($lead->fresh()->getAttributes(), JSON_THROW_ON_ERROR));

        $this->getJson('/portal/unified-crm/education-programs?q=Summit')
            ->assertOk()->assertJsonCount(1, 'programs')->assertJsonPath('programs.0.id', $next->id);
        $this->postJson($path, ['version' => $version(), 'programId' => $draft->id, 'stage' => 'Conditional Offer'])
            ->assertUnprocessable()->assertJsonValidationErrors('programId');
        $this->assertSame('Proposal Sent', $lead->fresh()->education_stage);
        $this->assertSame(0, ActivityLog::where('action', 'lead.crm_updated')->count());

        $oldVersion = $version();
        $response = $this->postJson($path, ['version' => $oldVersion, 'programId' => $next->id, 'stage' => 'Conditional Offer'])
            ->assertOk()->assertJsonPath('contact.educationProgram.id', $next->id)
            ->assertJsonPath('activity.actor', $editor->name);
        $changes = collect($response->json('activity.changes'))->keyBy('label');
        $this->assertSame('Previous course', $changes['Education program']['old']);
        $this->assertSame('Applied Management · Summit Polytechnic', $changes['Education program']['new']);
        $this->assertSame('Proposal Sent', $changes['Education stage']['old']);
        $this->assertSame('Conditional Offer', $changes['Education stage']['new']);
        $lead->refresh();
        $this->assertSame('Applied Management', $lead->preferred_course);
        $this->assertSame('Summit Polytechnic', $lead->student_school);
        $this->assertSame('2027-02-01', substr($lead->preferred_intake, 0, 10));
        $this->assertSame($clientChoice->id, (int) $lead->preferred_program_id);
        $this->assertTrue($chosenAt->equalTo($lead->preferred_program_chosen_at));
        $this->assertSame([$clientChoice->id], $lead->proposed_program_ids);

        $this->postJson($path, ['version' => $oldVersion, 'stage' => 'For Proposal'])->assertConflict();
        $this->postJson($path, ['version' => $version(), 'stage' => 'Conditional Offer'])
            ->assertOk()->assertJsonPath('activity', null);
        $this->assertSame(1, ActivityLog::where('action', 'lead.crm_updated')->count());
        $this->getJson('/portal/unified-crm/data')->assertOk()
            ->assertJsonPath('people.0.educationProgram.id', $next->id)
            ->assertJsonPath('leadActivity.'.$lead->id.'.0.id', $response->json('activity.id'));
    }
}
