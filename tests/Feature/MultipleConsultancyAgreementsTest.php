<?php

namespace Tests\Feature;

use App\Mail\TemplatedMessage;
use App\Models\Lead;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\ConsultancyReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MultipleConsultancyAgreementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_independent_reviews_preserve_fees_and_issue_only_the_selected_document(): void
    {
        $this->withoutVite();
        Mail::fake();
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        MessageTemplate::create([
            'key' => 'consultancy_agreement', 'department' => '', 'name' => 'Agreement',
            'channels' => ['email'], 'email_subject' => 'Your agreement',
            'email_body' => '{{tracker_url}}', 'is_active' => true,
        ]);

        $lead = Lead::create(['first_name' => 'QA', 'last_name' => 'Student', 'email' => 'student@example.test']);
        $generate = "/admin/leads/{$lead->id}/generate";
        $verify = "/consultancy-verification/{$lead->id}";
        $this->post($generate.'/consultancy_std_100', ['school_enrolment_fee' => 125000])->assertSessionHasNoErrors();
        $standard = $lead->refresh()->consultancy_review['review_key'];
        $this->post($generate.'/english_onshore_1000', ['currency' => 'nzd'])->assertSessionHasNoErrors();
        $english = $lead->refresh()->consultancy_review['review_key'];
        $this->assertNotSame($standard, $english);

        $this->get('/admin/leads/proposals-agreements')->assertInertia(fn ($page) => $page
            ->has('agreements.0.documents', 2));
        $this->get("/consultancy-verification?lead_id={$lead->id}&review={$standard}")->assertInertia(fn ($page) => $page
            ->has('proposals', 2)->where('selectedReviewKey', $standard)->where('counts.pending', 2));
        $this->assertCount(0, $lead->documents()->get());
        Mail::assertNothingOutgoing();

        $this->get($verify."/preview?review={$standard}")->assertOk()->assertSee('125,000');
        $this->get($verify."/preview?review={$english}")->assertOk()->assertSee('UNLIMITED mock test');
        $this->postJson($verify.'/approve')->assertUnprocessable();
        $this->post($verify."/approve?review={$standard}", ['verify_all' => true])->assertSessionHasNoErrors();

        $lead->refresh();
        $issuedStandard = $lead->documents()->sole();
        Storage::disk('local')->assertExists($issuedStandard->file_path);
        $this->assertSame($issuedStandard->id, ConsultancyReviewService::findReview($lead, $standard)['document_id']);
        $this->assertSame('pending', ConsultancyReviewService::findReview($lead, $english)['status']);
        $this->get('/admin/leads/proposals-agreements')->assertInertia(fn ($page) => $page
            ->has('agreements', 2)->where('agreements.0.documents.0.total_amount', 125000)
            ->where('agreements.1.documents.0.review_key', $english));
        Mail::assertQueued(TemplatedMessage::class, fn ($mail) => $mail->hasTo($lead->email)
            && $mail->attachmentFiles === [['path' => $issuedStandard->file_path, 'name' => $issuedStandard->original_name]]);
        $this->postJson($verify."/approve?review={$standard}")->assertUnprocessable();
        Mail::assertQueuedCount(1);

        $this->post($verify."/approve?review={$english}", ['verify_all' => true])->assertSessionHasNoErrors();
        $issuedEnglish = $lead->documents()->where('checklist_key', 'agree.engagement_english')->sole();
        Storage::disk('local')->assertExists([$issuedStandard->file_path, $issuedEnglish->file_path]);
        $this->assertSame('engagement-english-onshore-1000', $issuedEnglish->source_variant);
        $this->assertStringStartsWith('EngOnshore1000-', $issuedEnglish->original_name);
        Mail::assertQueued(TemplatedMessage::class, fn ($mail) => $mail->hasTo($lead->email)
            && str_contains($mail->markdownBody, '/english-agreements/'.$issuedEnglish->id.'?')
            && $mail->attachmentFiles === []);
        Mail::assertQueuedCount(2);
    }

    public function test_additional_review_survives_primary_deletion_and_is_scoped_to_its_lead(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $lead = Lead::create(['first_name' => 'QA', 'last_name' => 'Student']);
        // A pre-feature review has no key and must keep its legacy address when moved.
        $lead->update(['consultancy_review' => ['status' => 'pending', 'scenario' => 'english_offshore', 'items' => []]]);
        $new = ConsultancyReviewService::submit($lead, 'english_offshore', ['english_fee' => 650], null);
        $otherLead = Lead::create(['first_name' => 'Other', 'last_name' => 'Student']);
        $this->postJson("/consultancy-verification/{$otherLead->id}/approve?review={$new['review_key']}")->assertNotFound();
        $this->delete("/consultancy-verification/{$lead->id}/draft?review={$new['review_key']}", [
            'delete_token' => hash('sha256', json_encode($new, JSON_THROW_ON_ERROR)),
        ])->assertRedirect('/consultancy-verification')->assertSessionHasNoErrors();
        $this->get('/consultancy-verification')->assertInertia(fn ($page) => $page
            ->has('proposals', 1)->where('proposals.0.review_key', 'legacy'));
        $this->get('/admin/leads/proposals-agreements')->assertInertia(fn ($page) => $page
            ->where('agreements.0.documents.0.review_key', 'legacy'));
    }

    public function test_both_onshore_packages_use_the_corresponding_offshore_preview_and_defaults(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $lead = Lead::create(['first_name' => 'QA', 'last_name' => 'Student']);
        foreach (['' => 550, '_1000' => 1000] as $suffix => $expected) {
            $base = "/admin/leads/{$lead->id}/generate/";
            $onshore = $this->get($base."english_onshore{$suffix}/preview")->assertOk()->getContent();
            $offshore = $this->get($base."english_offshore{$suffix}/preview")->assertOk()->getContent();
            $this->assertSame($offshore, $onshore);
            $review = ConsultancyReviewService::submit($lead, 'english_onshore'.$suffix, [], null);
            $this->assertSame($expected, ConsultancyReviewService::totalAmount($review));
            $this->assertSame('nzd', $review['currency']);
        }
    }
}