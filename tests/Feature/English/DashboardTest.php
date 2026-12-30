<?php

namespace Tests\Feature\English;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private function plan(?string $type, bool $taken, ?Lead $learner = null): Lead
    {
        $learner ??= Lead::create(['first_name' => 'Test', 'last_name' => 'Learner']);
        $learner->studyPlans()->create([
            'preferred_course' => 'Business',
            'qualification_level' => 'Diploma',
            'english_test_taken' => $taken,
            'english_test_type' => $type,
        ]);

        return $learner;
    }

    public function test_counts_distinct_learners_by_status_and_test_family_and_excludes_archives(): void
    {
        $this->travelTo(now()->startOfMonth()->addDay());
        $pte = $this->plan('PTE Academic', true);
        $this->plan(' pte ', true, $pte);
        $this->plan('PTE', true);
        $this->plan('ielts academic ', true);
        $this->plan('IELTS', true);
        $this->plan('Other', true);
        $this->plan(null, true);
        $this->plan('PTE', false);
        $this->plan('IELTS', false);
        $this->plan('IELTS Academic', true)->delete();
        $this->plan('PTE', false)->delete();
        $this->plan('TOEFL iBT', true)->studyPlans()->update(['created_at' => now()->subWeek()]);

        $this->actingAs(User::factory()->create(['role' => 'english']))
            ->get('/portal/english/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('portal/english/Dashboard')
                ->where('learnerStats.total', 7)
                ->where('learnerStats.this_month', 6)
                ->where('learnerStats.ielts', 2)
                ->where('learnerStats.pte', 2)
                ->where('learnerStats.other', 2)
                ->where('learnerStats.unspecified', 1)
                ->where('learnerStats.pte_pending', 1)
                ->where('learnerStats.ielts_pending', 1)
                ->has('recentLearners', 8)
                ->where('recentLearners.7.test_type', 'TOEFL iBT')
            );
    }

    public function test_pending_choices_do_not_create_test_results(): void
    {
        $this->plan('PTE', false)->studyPlans()->update(['score_overall' => '72']);
        $this->plan('PTE Academic', false);
        $this->plan(null, false);

        $this->actingAs(User::factory()->create(['role' => 'english']))
            ->get('/portal/english/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('learnerStats.total', 0)
                ->where('learnerStats.this_month', 0)
                ->where('learnerStats.pte', 0)
                ->where('learnerStats.pte_pending', 2)
                ->has('recentLearners', 0)
            );
    }

    public function test_recording_review_completion_does_not_record_an_exam(): void
    {
        $learner = Lead::create([
            'first_name' => 'First Middle', 'last_name' => 'Example',
            'is_english_student' => true, 'english_stage' => 'PTE Review',
        ]);
        $other = Lead::create(['first_name' => 'Outside', 'last_name' => 'English']);
        $this->plan('PTE', false, $learner);
        $staff = User::factory()->create(['role' => 'english']);

        $this->actingAs($staff)->get('/portal/english/learners?search=First%20Example')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->has('learners.data', 1)->where('learners.data.0.id', $learner->id));
        $this->post("/portal/english/learners/{$other->id}/review-completion")->assertNotFound();
        $endpoint = "/portal/english/learners/{$learner->id}/review-completion";
        $this->post($endpoint)->assertRedirect()->assertSessionHasNoErrors();
        $review = $learner->englishReviewCompletion()->sole();
        $this->assertEquals($staff->id, $review->recorded_by);
        $this->travel(1)->minute();
        $this->post($endpoint)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals($review->recorded_at, $review->fresh()->recorded_at);
        $this->assertDatabaseCount('english_review_completions', 1);

        $this->get('/portal/english/dashboard')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('completedReviews.data.0.learner_id', $learner->id)
                ->where('learnerStats.total', 0)
                ->where('learnerStats.pte_pending', 1)
                ->has('recentLearners', 0));
        $learner->delete();
        $this->get('/portal/english/dashboard')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('completedReviews.data', 0));
    }
}
