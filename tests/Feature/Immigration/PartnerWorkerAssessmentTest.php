<?php

namespace Tests\Feature\Immigration;

use App\Models\{Assessment, FamilyIntake, Lead, LeadDocument, User, VisaType, WorkIntake};
use App\Services\Immigration\CaseAssessmentDraft;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Mail, Notification, Storage};
use Tests\TestCase;

class PartnerWorkerAssessmentTest extends TestCase
{
    use RefreshDatabase;

    private const START = '/portal/lead/visa-assessment/partner-worker';
    private const ASSESSMENT = '/portal/lead/visa-assessment';

    private function caseFor(string $code, string $name): array
    {
        $visa = VisaType::create(['code' => $code, 'name' => $name, 'category' => 'Work']);
        $case = Lead::create([
            'first_name' => 'Test', 'last_name' => 'Applicant', 'email' => strtolower($code).'@example.test',
            'is_immigration_case' => true, 'inz_visa_type' => $visa->name, 'portal_invitation_status' => 'accepted',
        ]);

        return [$case, $visa, User::factory()->create(['role' => 'lead', 'lead_id' => $case->id, 'is_active' => true])];
    }

    public function test_forms_starts_a_single_partner_assessment_and_saves_answers_to_the_linked_case(): void
    {
        $this->withoutVite();
        Mail::fake();
        Notification::fake();
        Storage::fake('local');
        [$case, $visa, $client] = $this->caseFor('PRAEWV', CaseAssessmentDraft::PARTNER_WORKER_VISA);
        $other = Lead::create(['first_name' => 'Unrelated', 'last_name' => 'Applicant', 'email' => $case->email, 'is_immigration_case' => true]);
        $this->actingAs($client)->get('/portal/lead/forms')->assertInertia(fn ($page) => $page
            ->where('cards.0.href', self::START)->where('cards.0.method', 'post'));
        $this->assertDatabaseCount('family_intakes', 0);

        $this->post(self::START, ['lead_id' => $other->id])->assertRedirect(self::ASSESSMENT);
        $this->post(self::START)->assertRedirect(self::ASSESSMENT);
        $this->assertDatabaseCount('assessments', 1);
        $this->assertDatabaseCount('family_intakes', 1);
        $this->assertDatabaseCount('work_intakes', 0);
        $this->assertNull($other->fresh()->assessment_id);

        $assessment = Assessment::findOrFail($case->fresh()->assessment_id);
        $this->assertSame($visa->id, $assessment->visa_type_id);
        $this->assertInstanceOf(FamilyIntake::class, $assessment->intakeable);
        $this->get(self::ASSESSMENT)->assertInertia(fn ($page) => $page
            ->where('assessment.type', 'family')
            ->where('assessment.values.applying_as', 'Partner')
            ->where('assessment.values.visa_type', $visa->name)
            ->where('assessment.read_only_fields', ['applying_as', 'visa_type']));

        $this->post(self::ASSESSMENT, ['field_values' => [
            'current_country' => 'Philippines', 'partner_living_together' => 'Yes',
            'visa_type' => 'Post-Study Work Visa', 'applying_as' => 'Dependent child',
        ]])->assertRedirect()->assertSessionHasNoErrors();
        $intake = $assessment->intakeable()->firstOrFail();
        $this->assertSame('Yes', $intake->partner_living_together);
        $this->assertSame($visa->name, $intake->visa_type);
        $this->assertSame('Partner', $intake->applying_as);
        $this->assertSame($assessment->id, $case->fresh()->assessment_id);
        $this->assertSame($visa->name, $case->fresh()->inz_visa_type);
        $document = LeadDocument::where('lead_id', $case->id)->where('source_variant', 'vif')->sole();
        Storage::disk('local')->assertExists($document->file_path);

        $staff = User::factory()->create(['role' => 'immigration_manager']);
        $this->actingAs($staff)->getJson("/portal/immigration/intakes/family/{$intake->id}/data")
            ->assertOk()->assertJsonFragment(['key' => 'partner_living_together', 'value' => 'Yes']);
        Mail::assertNothingSent();
    }

    public function test_staff_invitation_prepares_the_same_family_draft_and_other_work_cases_keep_their_route(): void
    {
        $this->withoutVite();
        Mail::fake();
        [$case, $visa] = $this->caseFor('PRAEWV', CaseAssessmentDraft::PARTNER_WORKER_VISA);
        $staff = User::factory()->create(['role' => 'immigration_manager']);
        $this->actingAs($staff)->post("/portal/immigration/cases/{$case->id}/assessment-invitation")
            ->assertRedirect()->assertSessionHasNoErrors();
        $assessment = Assessment::findOrFail($case->fresh()->assessment_id);
        $this->assertSame($visa->id, $assessment->visa_type_id);
        $this->assertInstanceOf(FamilyIntake::class, $assessment->intakeable);

        foreach (['WORK_AEWV' => 'Accredited Employer Work Visa', 'PSWV' => 'Post-Study Work Visa'] as $code => $name) {
            [$other, $workVisa, $client] = $this->caseFor($code, $name);
            $this->actingAs($client)->get('/portal/lead/forms')->assertInertia(fn ($page) => $page
                ->where('cards.0.href', '/work-interest')->missing('cards.0.method'));
            $this->post(self::START)->assertNotFound();
            $this->assertNull($other->fresh()->assessment_id);
            $this->actingAs($staff)->post("/portal/immigration/cases/{$other->id}/assessment-invitation")
                ->assertRedirect()->assertSessionHasNoErrors();
            $otherAssessment = Assessment::findOrFail($other->fresh()->assessment_id);
            $this->assertSame($workVisa->id, $otherAssessment->visa_type_id);
            $this->assertInstanceOf(WorkIntake::class, $otherAssessment->intakeable);
        }
    }

    public function test_read_only_staff_preview_and_existing_assessment_are_preserved(): void
    {
        [$case, $visa, $client] = $this->caseFor('PRAEWV', CaseAssessmentDraft::PARTNER_WORKER_VISA);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->withSession(['lead_portal_preview_id' => $case->id])->post(self::START)
            ->assertRedirect()->assertSessionHas('error');
        $this->assertNull($case->fresh()->assessment_id);

        $existing = WorkIntake::create([
            'intake_id' => 'CASE-EXISTING-WORK', 'status' => 'Draft',
            'first_name' => $case->first_name, 'family_name' => $case->last_name, 'email' => $case->email,
        ]);
        $assessment = Assessment::createForIntake($existing, $visa);
        $case->forceFill(['assessment_id' => $assessment->id])->save();

        $this->actingAs($client)->post(self::START)->assertRedirect(self::ASSESSMENT);
        $this->assertSame($assessment->id, $case->refresh()->assessment_id);
        $this->assertDatabaseCount('family_intakes', 0);
        $this->assertDatabaseCount('assessments', 1);
    }
}
