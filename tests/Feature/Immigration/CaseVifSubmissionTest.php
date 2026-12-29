<?php

namespace Tests\Feature\Immigration;

use App\Models\{Assessment, FamilyIntake, Lead, LeadDocument, User, VisaType};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Mail, Notification, Storage};
use Tests\TestCase;

class CaseVifSubmissionTest extends TestCase
{
    use RefreshDatabase;

    private function caseRecord(array $overrides = []): Lead
    {
        return Lead::create($overrides + [
            'first_name' => 'Test', 'last_name' => 'Applicant', 'email' => 'vif@example.test',
            'dob' => '1993-06-11', 'source' => 'free-assessment',
            'is_immigration_case' => true, 'inz_visa_type' => 'Test Partnership Visa',
        ]);
    }

    private function visa(): VisaType
    {
        return VisaType::create(['code' => 'FAMILY', 'name' => 'Test Partnership Visa', 'category' => 'Partnership']);
    }

    private function vif(Lead $lead): ?array
    {
        return $this->get("/portal/immigration/cases/{$lead->id}/profile?tab=documents")
            ->assertOk()->inertiaProps()['vif'];
    }

    public function test_client_submission_opens_the_linked_vif_and_preserves_review(): void
    {
        $this->withoutVite();
        Mail::fake();
        Notification::fake();
        Storage::fake('local');
        $this->visa();
        $lead = $this->caseRecord();
        $staff = User::factory()->create(['role' => 'admin']);
        $this->actingAs($staff)->post("/portal/immigration/cases/{$lead->id}/assessment-invitation")
            ->assertRedirect()->assertSessionHasNoErrors();
        $assessment = Assessment::findOrFail($lead->refresh()->assessment_id);
        $this->assertNull($this->vif($lead));

        $lead->update(['portal_invitation_status' => 'accepted']);
        $client = User::factory()->create(['role' => 'lead', 'lead_id' => $lead->id]);
        $url = '/portal/lead/visa-assessment';
        $this->actingAs($client)->get($url)->assertOk()
            ->assertInertia(fn ($page) => $page->where('assessment.can_submit', true));
        $this->post($url, ['field_values' => ['current_country' => 'Test Country']])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('draft', $assessment->fresh()->status);
        $this->assertNull($this->actingAs($staff)->vif($lead));

        $this->actingAs($client)->post($url, ['field_values' => [], 'submit_assessment' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('submitted', $assessment->fresh()->status);
        $this->assertSame('Submitted', $assessment->intakeable->fresh()->status);
        $document = LeadDocument::where('lead_id', $lead->id)->where('source_variant', 'vif')->sole();
        $this->assertSame(LeadDocument::STATUS_CHECKED, $document->status);
        Storage::disk('local')->assertExists($document->file_path);
        $this->get('/portal/lead/vif')->assertForbidden();
        $this->post($url, ['field_values' => [], 'submit_assessment' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($document->file_path, $document->fresh()->file_path);

        $vif = $this->actingAs($staff)->vif($lead);
        $this->assertSame('family', $vif['type']);
        $this->assertSame($assessment->intakeable_id, $vif['id']);
        $this->get($vif['preview_url'])->assertOk();
    }

    public function test_partner_residence_card_and_vif_use_family_even_with_a_work_catalogue_category(): void
    {
        $this->withoutVite();
        Mail::fake();
        Notification::fake();
        $name = 'Partner of a New Zealander Resident Visa';
        $visa = VisaType::create(['code' => 'PARTNER_RES', 'name' => $name, 'category' => 'Work']);
        $lead = $this->caseRecord(['inz_visa_type' => $name, 'portal_invitation_status' => 'accepted']);
        $client = User::factory()->create(['role' => 'lead', 'lead_id' => $lead->id]);
        $staff = User::factory()->create(['role' => 'admin']);

        $this->actingAs($client)->get('/portal/lead/forms')->assertOk()
            ->assertInertia(fn ($page) => $page->where('cards.0.href', '/family-interest'));
        $work = \App\Models\WorkIntake::create([
            'intake_id' => 'WI-VIF-TEST', 'first_name' => 'Test', 'family_name' => 'Applicant',
            'email' => $lead->email, 'dob' => '1993-06-11', 'status' => 'Submitted',
        ]);
        $workVisa = VisaType::create(['code' => 'AEWV', 'name' => 'Accredited Employer Work Visa', 'category' => 'Work']);
        Assessment::createForIntake($work, $workVisa);
        $this->assertNull($this->actingAs($staff)->vif($lead));

        $this->actingAs($client)->post('/family-interest', [
            'first_name' => 'Test', 'family_name' => 'Applicant', 'dob' => '1993-06-11',
            'email' => $lead->email, 'phone' => '+64215550000', 'applying_as' => 'Partner',
            'visa_type' => $name, 'declaration_accepted' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $family = FamilyIntake::sole();
        $this->assertSame($family->id, $this->actingAs($staff)->vif($lead)['id']);
        $this->assertSame('family', $this->vif($lead)['type']);

        $invitedCase = $this->caseRecord(['email' => 'invited@example.test', 'inz_visa_type' => $visa->name]);
        $this->post("/portal/immigration/cases/{$invitedCase->id}/assessment-invitation")
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertInstanceOf(FamilyIntake::class, Assessment::findOrFail($invitedCase->fresh()->assessment_id)->intakeable);
    }

    public function test_preview_recovers_an_existing_submission_only_for_its_verified_case(): void
    {
        $this->withoutVite();
        $visa = $this->visa();
        $staff = User::factory()->create(['role' => 'admin']);
        $lead = $this->caseRecord();
        $differentApplicant = $this->caseRecord(['first_name' => 'Different', 'dob' => '1991-03-01']);
        $this->actingAs($staff);
        $this->assertNull($this->vif($lead));

        $intake = FamilyIntake::create([
            'intake_id' => 'FV-VIF-TEST', 'first_name' => 'Test', 'family_name' => 'Applicant',
            'email' => $lead->email, 'dob' => '1993-06-11', 'status' => 'Submitted',
        ]);
        $assessment = Assessment::createForIntake($intake, $visa);
        $this->assertSame($intake->id, $this->vif($lead)['id']);
        $this->assertNull($lead->fresh()->assessment_id);
        $this->assertNull($this->vif($differentApplicant));

        $workVisa = VisaType::create(['code' => 'TEST-WORK', 'name' => 'Test Work Visa', 'category' => 'Work']);
        $lead->update(['inz_visa_type' => $workVisa->name]);
        $this->assertNull($this->vif($lead));
        $lead->update(['inz_visa_type' => $visa->name]);

        $duplicate = $this->caseRecord();
        $this->assertNull($this->vif($lead));
        $this->assertNull($this->vif($duplicate));

        $lead->update(['assessment_id' => $assessment->id]);
        $this->assertSame($intake->id, $this->vif($lead)['id']);
        $this->assertNull($this->vif($duplicate));
        $this->actingAs(User::factory()->create(['role' => 'education']))
            ->get("/portal/immigration/cases/{$lead->id}/profile")->assertForbidden();
    }

    public function test_submitted_free_assessment_is_visible_separately_from_the_student_checklist(): void
    {
        $this->withoutVite();
        $visa = VisaType::create(['code' => 'STUDENT', 'name' => 'Student Visa', 'category' => 'Student']);
        $case = $this->caseRecord(['inz_visa_type' => $visa->name, 'status' => 'Submitted']);
        $case->forceFill(['created_at' => '2026-10-04 01:00:00'])->save();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $url = "/portal/immigration/cases/{$case->id}/profile?tab=documents";

        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->where('vif', null)
            ->where('checklist.items.0.status', 'not_submitted')
            ->has('submittedAssessmentVifs', 1)
            ->where('submittedAssessmentVifs.0.type', 'free')
            ->where('submittedAssessmentVifs.0.id', $case->id)
            ->where('submittedAssessmentVifs.0.source_label', 'Free Assessment')
            ->where('submittedAssessmentVifs.0.submitted_at', '2026-10-04T01:00:00+00:00'));

        $this->get("/portal/immigration/assessments/free/{$case->id}/data")->assertOk()->assertJsonPath('name', 'Test Applicant');
        $this->get("/portal/immigration/intakes/free/{$case->id}/preview")->assertOk()->assertSee('Test Applicant');
        $this->get("/portal/immigration/intakes/free/{$case->id}/pdf")->assertOk()->assertDownload('Test Applicant VIF.pdf');
        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->has('submittedAssessmentVifs', 1));
        $this->assertDatabaseCount('lead_documents', 0);

        $case->update(['status' => 'Draft']);
        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->has('submittedAssessmentVifs', 0));
    }

    public function test_verified_legacy_student_form_updates_only_its_case_and_preserves_uploads(): void
    {
        $this->withoutVite();
        $visa = VisaType::create(['code' => 'STUDENT', 'name' => 'Student Visa', 'category' => 'Student']);
        $case = $this->caseRecord(['inz_visa_type' => $visa->name, 'source' => 'manual']);
        $relative = $this->caseRecord([
            'inz_visa_type' => $visa->name, 'source' => 'manual', 'first_name' => 'Relative', 'dob' => '1996-05-07',
        ]);
        $source = \App\Models\StudentIntake::create([
            'intake_id' => 'ST-VIF-LEGACY', 'first_name' => $case->first_name, 'family_name' => $case->last_name,
            'email' => $case->email, 'dob' => $case->dob, 'status' => 'Submitted',
        ]);
        Assessment::createForIntake($source, $visa);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $path = "/portal/immigration/cases/{$case->id}/profile?tab=documents";
        $this->get($path)->assertOk()->assertInertia(fn ($page) => $page
            ->where('vif.id', $source->id)
            ->where('vif.checklist_key', 'svf')
            ->where('checklist.items.0.status', LeadDocument::STATUS_SUBMITTED)
            ->has('submittedAssessmentVifs', 0));
        $this->get("/portal/immigration/intakes/student/{$source->id}/preview")->assertOk()->assertSee('Test Applicant');
        $this->assertNull($this->vif($relative));

        $duplicate = $this->caseRecord(['inz_visa_type' => $visa->name, 'source' => 'manual']);
        $this->get($path)->assertOk()->assertInertia(fn ($page) => $page
            ->where('submittedAssessmentNeedsReview', true)->where('vif', null));
        $this->assertNull($this->vif($duplicate));

        \App\Models\PreScreening::create([
            'subject_type' => $source::class, 'subject_id' => $source->id,
            'converted_lead_id' => $case->id, 'status' => \App\Models\PreScreening::STATUS_CONVERTED,
        ]);
        $doc = LeadDocument::create([
            'lead_id' => $case->id, 'checklist_key' => 'svf', 'file_path' => 'lead-documents/existing.pdf',
            'original_name' => 'Existing upload.pdf', 'mime' => 'application/pdf', 'size' => 10,
            'status' => LeadDocument::STATUS_APPROVED, 'source' => LeadDocument::SOURCE_UPLOAD,
        ]);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->get($path)->assertOk()->assertInertia(fn ($page) => $page
                ->where('vif.id', $source->id)
                ->where('checklist.items.0.document_id', $doc->id)
                ->where('checklist.items.0.status', LeadDocument::STATUS_APPROVED)
                ->where('submittedAssessmentNeedsReview', false));
        }
        $this->assertDatabaseCount('lead_documents', 1);
        $this->assertNull($this->vif($duplicate));
    }
}
