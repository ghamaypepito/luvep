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
        $this->assertSame(LeadDocument::STATUS_SUBMITTED, $document->status);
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
}
