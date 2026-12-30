<?php

namespace Tests\Feature\English;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LearnerCreationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_learner_uses_the_existing_profile_and_can_add_another_pathway(): void
    {
        Notification::fake();
        $this->actingAs(User::factory()->create(['role' => 'english']));
        $this->post('/portal/english/learners', [
            'first_name' => 'New', 'last_name' => 'Learner', 'email' => 'NEW@example.test',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $learner = Lead::where('email', 'new@example.test')->sole();
        $this->assertTrue((bool) $learner->is_english_student);
        $this->assertSame('PTE Review', $learner->english_stage);

        $this->withoutVite()->get("/portal/english/leads/{$learner->id}?tab=documents")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('portal/english/LeadDetails')->where('lead.id', $learner->id));
        $this->post("/clients/{$learner->id}/pathways", ['pathway' => 'education'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue((bool) $learner->fresh()->is_student);
        $this->assertDatabaseCount('leads', 1);
    }

    public function test_matching_existing_contact_blocks_creation_without_attaching_a_pathway(): void
    {
        $case = Lead::create([
            'first_name' => 'Existing', 'last_name' => 'Case', 'email' => 'existing@example.test',
            'phone' => '+64 (21) 222-3333', 'is_immigration_case' => true,
        ]);
        $this->actingAs(User::factory()->create(['role' => 'english']));
        foreach ([['email' => 'EXISTING@example.test'], ['phone' => '+64212223333']] as $contact) {
            $this->post('/portal/english/learners', ['first_name' => 'Existing', 'last_name' => 'Case'] + $contact)
                ->assertSessionHasErrors('identity');
        }

        $this->assertFalse((bool) $case->fresh()->is_english_student);
        $this->assertDatabaseCount('leads', 1);
    }

    public function test_a_learner_can_be_added_with_only_one_name(): void
    {
        Lead::create(['first_name' => 'Existing', 'last_name' => 'Learner']);
        $this->actingAs(User::factory()->create(['role' => 'english']));

        $this->post('/portal/english/learners', ['first_name' => 'Aroha', 'last_name' => ''])
            ->assertRedirect()->assertSessionHasNoErrors();

        $learner = Lead::where('first_name', 'Aroha')->sole();
        $this->assertSame('', $learner->last_name);
        $this->assertNull($learner->email);
        $this->assertNull($learner->phone);
        $this->assertTrue((bool) $learner->is_english_student);
    }
}
