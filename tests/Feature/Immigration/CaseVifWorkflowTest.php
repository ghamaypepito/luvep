<?php

namespace Tests\Feature\Immigration;

use App\Mail\PrivateCaseVif;
use App\Models\{Assessment, CaseDependent, CaseVifLink, Lead, StudentIntake, User, VisaType};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Auth, Mail};
use Tests\TestCase;

class CaseVifWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function visa(string $code = 'STUDENT'): VisaType
    {
        return VisaType::create(['code' => $code, 'name' => "Test {$code} Visa", 'category' => 'Student']);
    }

    private function caseRecord(VisaType $visa, array $overrides = []): Lead
    {
        return Lead::create($overrides + [
            'first_name' => 'Riley', 'last_name' => 'Example', 'email' => 'family@example.test',
            'dob' => '1998-02-11', 'is_immigration_case' => true, 'inz_visa_type' => $visa->name,
        ]);
    }

    public function test_request_works_for_a_guest_and_reuses_a_pending_link_without_replacing_the_case_assessment(): void
    {
        $this->withoutVite();
        Mail::fake();
        $staff = User::factory()->create(['role' => 'admin']);
        $visa = $this->visa();
        $case = $this->caseRecord($visa);
        $other = $this->caseRecord($this->visa('STUDENT2'));
        $base = "/portal/immigration/cases/{$case->id}";
        $data = ['visa_type_id' => $visa->id, 'recipient' => $case->email];
        $this->actingAs($staff)->post($base.'/vif/request', $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($base.'/vif/request', $data)->assertRedirect()->assertSessionHasNoErrors();
        $url = Mail::sent(PrivateCaseVif::class)->first()->formUrl;
        Mail::assertSent(PrivateCaseVif::class, 2);
        $this->assertSame($url, Mail::sent(PrivateCaseVif::class)->last()->formUrl);
        $this->assertDatabaseCount('case_vif_links', 1);
        $this->assertNull($case->fresh()->assessment_id);
        $this->assertDatabaseMissing('users', ['lead_id' => $case->id]);

        Auth::forgetGuards();
        $this->get($url)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertInertia(fn ($page) => $page->component('visa/PrivateCaseVif')->where('assessment.type', 'student')->missing('lead'));
        $this->post($url, ['field_values' => ['school_name' => 'Test College', 'dob' => '2000-01-01']])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Draft', StudentIntake::sole()->status);
        $this->assertSame('1998-02-11', StudentIntake::sole()->dob->toDateString());
        $this->post($url, ['field_values' => [], 'submit_assessment' => true])->assertStatus(303)->assertSessionHasNoErrors();
        $this->post($url, ['field_values' => ['school_name' => 'Overwrite'], 'submit_assessment' => true])->assertStatus(303);
        $this->assertSame('Test College', StudentIntake::sole()->school_name);
        $this->get($url)->assertInertia(fn ($page) => $page->where('assessment', null));
        $this->travel(8)->days();
        $this->get($url)->assertForbidden();
        $this->travelBack();

        $this->actingAs($staff)->get($base.'/profile?tab=documents')->assertOk()
            ->assertInertia(fn ($page) => $page->where('vif.type', 'student')->where('vif.applicant', 'Riley Example')->where('vif.visa', $visa->name));
        $this->get("/portal/immigration/cases/{$other->id}/profile?tab=documents")->assertOk()
            ->assertInertia(fn ($page) => $page->where('vif', null)->has('submittedAssessmentVifs', 0));
    }

    public function test_manual_link_checks_identity_and_visa_and_keeps_a_dependant_out_of_the_principal_checklist(): void
    {
        $this->withoutVite();
        $staff = User::factory()->create(['role' => 'admin']);
        $visa = $this->visa();
        $otherVisa = $this->visa('STUDENT2');
        $case = $this->caseRecord($visa);
        $dependent = CaseDependent::create(['lead_id' => $case->id, 'visa_type_id' => $otherVisa->id,
            'relationship' => 'child', 'first_name' => 'Alex', 'family_name' => 'Example', 'dob' => '2009-04-13']);
        $source = StudentIntake::create(['intake_id' => 'ST-VIF-QA', 'first_name' => 'Alex', 'family_name' => 'Example',
            'email' => $case->email, 'dob' => '2009-04-13', 'status' => 'Submitted']);
        Assessment::createForIntake($source, $otherVisa);
        $base = "/portal/immigration/cases/{$case->id}";
        $data = ['source_type' => 'student', 'reference' => $source->intake_id, 'visa_type_id' => $otherVisa->id, 'dependent_id' => $dependent->id, 'confirmed' => true];
        $this->actingAs($staff)->postJson($base.'/vif/link', array_replace($data, ['dependent_id' => null, 'visa_type_id' => $visa->id]))->assertUnprocessable();
        $this->postJson($base.'/vif/review', array_replace($data, ['visa_type_id' => $visa->id]))->assertUnprocessable();
        $this->postJson($base.'/vif/review', $data)->assertOk()->assertJsonPath('target.applicant', 'Alex Example');
        for ($retry = 0; $retry < 2; $retry++) {
            $this->post($base.'/vif/link', $data)->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertSame($dependent->id, CaseVifLink::sole()->dependent_id);
        $this->get($base.'/profile?tab=documents')->assertOk()->assertInertia(fn ($page) => $page->where('vif', null)
            ->has('submittedAssessmentVifs', 1)->where('submittedAssessmentVifs.0.applicant', 'Alex Example')
            ->where('submittedAssessmentVifs.0.visa', $otherVisa->name));
        $this->get("/portal/immigration/intakes/student/{$source->id}/preview")->assertOk();
    }
}
