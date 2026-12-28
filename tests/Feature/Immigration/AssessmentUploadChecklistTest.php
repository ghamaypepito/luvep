<?php

namespace Tests\Feature\Immigration;

use App\Models\Assessment;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use App\Models\VisaType;
use App\Models\WorkIntake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AssessmentUploadChecklistTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Mail::fake();
        Notification::fake();
        $this->actingAs(User::factory()->create(['role' => 'immigration_manager']));
    }

    private function assessment(array $uploads): Assessment
    {
        foreach ($uploads as $paths) {
            foreach ($paths as $path) {
                Storage::disk('local')->put($path, '%PDF-1.4 test');
            }
        }
        $visa = VisaType::create([
            'code' => 'CHECKLIST_TEST', 'name' => 'Test Work Visa',
            'checklist_items' => [
                ['key' => 'passport_pdf', 'label' => 'Passport (PDF)', 'category' => 'Identity'],
                ['key' => 'passport_bio_page', 'label' => 'Passport biographical page', 'category' => 'Identity'],
                ['key' => 'cv', 'label' => 'Updated CV', 'category' => 'Employment'],
                ['key' => 'transcript', 'label' => 'Academic transcript', 'category' => 'Education'],
                ['key' => 'sponsor_nz_visa', 'label' => 'Sponsor’s current visa', 'category' => 'Sponsorship'],
            ],
        ]);
        $intake = WorkIntake::create([
            'intake_id' => 'WORK-CHECKLIST', 'first_name' => 'Test', 'family_name' => 'Applicant',
            'email' => 'shared@example.test', 'dob' => '1992-01-05', 'status' => 'Submitted',
            'document_files' => $uploads,
        ]);

        return Assessment::create([
            'visa_type_id' => $visa->id, 'intakeable_type' => WorkIntake::class, 'intakeable_id' => $intake->id,
            'applicant_first_name' => 'Test', 'applicant_last_name' => 'Applicant',
            'applicant_email' => $intake->email, 'status' => 'submitted',
        ]);
    }

    public function test_conversion_matches_source_categories_and_leaves_ambiguous_types_in_other(): void
    {
        $assessment = $this->assessment([
            'passport' => ['work-intakes/test/passport.pdf'], 'cv' => ['work-intakes/test/cv.pdf'],
            'education_certs' => ['work-intakes/test/education.pdf'], 'visa_copies' => ['work-intakes/test/visa.pdf'],
        ]);
        $relative = Lead::create([
            'first_name' => 'Relative', 'last_name' => 'Applicant', 'email' => 'shared@example.test',
            'dob' => '1991-01-05', 'is_immigration_case' => true,
        ]);

        $url = "/portal/immigration/assessments/{$assessment->id}/convert-to-case";
        $data = ['intake_type' => 'work', 'intake_id' => $assessment->intakeable_id];
        $this->post($url, $data)->assertSessionHas('success');
        $case = Lead::where('assessment_id', $assessment->id)->sole();
        $this->post($url, $data)->assertSessionHas('success');

        $this->assertSame(['cv', 'education_certs', 'passport_pdf', 'visa_copies'],
            $case->documents()->pluck('checklist_key')->sort()->values()->all());
        $this->assertTrue($relative->documents()->doesntExist());
        $this->assertSame(LeadDocument::STATUS_SUBMITTED, $case->documents()->where('checklist_key', 'passport_pdf')->sole()->status);
    }

    public function test_staff_can_assign_an_unmatched_file_without_creating_a_copy(): void
    {
        $assessment = $this->assessment([]);
        $case = Lead::create([
            'first_name' => 'Test', 'last_name' => 'Applicant', 'assessment_id' => $assessment->id,
            'is_immigration_case' => true, 'inz_visa_type' => $assessment->visaType->name,
        ]);
        $doc = $case->documents()->create([
            'original_name' => 'Passport.pdf', 'file_path' => 'work-intakes/test/passport.pdf',
            'source' => 'upload', 'status' => LeadDocument::STATUS_SUBMITTED,
        ]);
        $url = "/portal/immigration/cases/{$case->id}/documents/{$doc->id}/checklist";
        $this->patch($url, ['checklist_key' => 'svf'])->assertSessionHasErrors('checklist_key');
        $this->assertNull($doc->fresh()->checklist_key);
        $this->patch($url, ['checklist_key' => 'passport_pdf'])->assertSessionHas('success');
        $this->assertSame('passport_pdf', $doc->fresh()->checklist_key);
        $this->assertSame(1, $case->documents()->count());
    }

    public function test_repair_is_repeatable_and_refuses_a_conflicting_applicant(): void
    {
        $path = 'work-intakes/test/passport.pdf';
        $assessment = $this->assessment(['passport' => [$path]]);
        $case = Lead::create([
            'first_name' => 'Test', 'last_name' => 'Applicant', 'email' => 'shared@example.test', 'dob' => '1970-01-05',
            'assessment_id' => $assessment->id, 'is_immigration_case' => true,
            'inz_visa_type' => $assessment->visaType->name,
        ]);
        $doc = $case->documents()->create([
            'checklist_key' => 'passport', 'original_name' => 'Passport.pdf', 'file_path' => $path,
            'source' => 'upload', 'status' => LeadDocument::STATUS_APPROVED, 'note' => 'Prior review',
        ]);
        $args = ['--case' => (string) $case->id, '--apply' => true];
        $this->artisan('case:repair-assessment-checklist', $args)
            ->expectsOutputToContain('Review the date of birth')->assertSuccessful();
        $this->assertSame('passport', $doc->fresh()->checklist_key);

        $case->update(['dob' => '1992-01-05']);
        $this->artisan('case:repair-assessment-checklist', ['--case' => (string) $case->id])
            ->expectsOutputToContain('Dry run: 1 matched')->assertSuccessful();
        $this->assertSame('passport', $doc->fresh()->checklist_key);
        $this->artisan('case:repair-assessment-checklist', $args)->assertSuccessful();
        $this->artisan('case:repair-assessment-checklist', $args)
            ->expectsOutputToContain('Applied corrections: 0 matched')->assertSuccessful();
        $this->assertSame(1, $case->documents()->count());
        $this->assertSame('passport_pdf', $doc->fresh()->checklist_key);
        $this->assertSame($path, $doc->fresh()->file_path);
        $this->assertSame(LeadDocument::STATUS_APPROVED, $doc->fresh()->status);
        $this->assertSame('Prior review', $doc->fresh()->note);
    }
}
