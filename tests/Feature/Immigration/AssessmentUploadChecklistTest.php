<?php

namespace Tests\Feature\Immigration;

use App\Models\Assessment;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use App\Models\VisaType;
use App\Models\WorkIntake;
use App\Models\FamilyIntake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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

    public function test_same_named_passports_with_explicit_owners_land_in_separate_family_checklist_rows(): void
    {
        $this->withoutVite();
        VisaType::create(['code' => 'FAMILY', 'name' => 'Family Visa (Partner / Child)', 'checklist_items' => [
            ['key' => 'passport_pdf', 'label' => 'Passport (PDF)', 'category' => 'Identity'],
            ['key' => 'passport_bio_page', 'label' => 'Passport biographical page', 'category' => 'Identity'],
            ['key' => 'sponsor_passport', 'label' => 'Passport of Sponsor', 'category' => 'Sponsor Documents'],
            ['key' => 'cv', 'label' => 'CV', 'category' => 'Employment'],
        ]]);
        $details = ['first_name' => 'Synthetic', 'family_name' => 'Family', 'dob' => '1990-01-01',
            'email' => 'typed-family@example.test', 'phone' => '+6400000000'];
        $this->post('/family-interest', $details + ['document_files' => [
            'typed_applicant_passport_pdf' => [UploadedFile::fake()->image('wrong-format.png')],
        ]])->assertSessionHasErrors('document_files.typed_applicant_passport_pdf.0');

        $this->post('/family-interest', $details + ['document_files' => [
            'typed_applicant_passport_pdf' => [UploadedFile::fake()->create('Passport.pdf', 1, 'application/pdf')],
            'typed_applicant_passport_bio_page' => [UploadedFile::fake()->create('Passport.pdf', 1, 'application/pdf')],
            'typed_sponsor_passport_pdf' => [UploadedFile::fake()->create('Passport.pdf', 1, 'application/pdf')],
            'typed_family_cv' => [UploadedFile::fake()->create('CV.pdf', 1, 'application/pdf')],
            'passport' => [UploadedFile::fake()->create('Legacy.pdf', 1, 'application/pdf'), UploadedFile::fake()->create('Legacy.pdf', 1, 'application/pdf')],
        ]])->assertSessionHasNoErrors();
        $intake = FamilyIntake::sole();
        $assessment = Assessment::sole();
        $url = "/portal/immigration/assessments/{$assessment->id}/convert-to-case";
        $data = ['intake_type' => 'family', 'intake_id' => $intake->id];
        $this->post($url, $data)->assertSessionHas('success');
        $this->post($url, $data)->assertSessionHas('success');
        $case = Lead::where('assessment_id', $assessment->id)->sole();
        $this->assertSame(6, $case->documents()->count());
        foreach ([
            'typed_applicant_passport_pdf' => 'passport_pdf',
            'typed_applicant_passport_bio_page' => 'passport_bio_page',
            'typed_sponsor_passport_pdf' => 'sponsor_passport',
            'typed_family_cv' => 'typed_family_cv',
        ] as $source => $target) {
            $path = $intake->document_files[$source][0];
            Storage::disk('local')->assertExists($path);
            $this->assertSame($target, $case->documents()->where('file_path', $path)->sole()->checklist_key);
        }
        $this->assertSame(2, $case->documents()->where('checklist_key', 'passport')->count());
        $this->assertSame(0, $case->documents()->where('checklist_key', 'cv')->count());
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

    public function test_staff_can_move_an_assigned_file_with_its_review_intact(): void
    {
        $assessment = $this->assessment([]);
        $case = Lead::create([
            'first_name' => 'Test', 'last_name' => 'Applicant', 'assessment_id' => $assessment->id,
            'is_immigration_case' => true, 'inz_visa_type' => $assessment->visaType->name,
        ]);
        $approved = $case->documents()->create([
            'checklist_key' => 'passport_pdf', 'original_name' => 'Academic transcript.pdf',
            'file_path' => 'work-intakes/test/transcript.pdf', 'source' => 'upload',
            'status' => LeadDocument::STATUS_APPROVED, 'reviewed_by' => auth()->id(),
            'reviewed_at' => '2026-11-10 14:00:00', 'note' => 'Reviewed transcript',
        ]);
        $pending = $case->documents()->create([
            'checklist_key' => 'passport_pdf', 'original_name' => 'CV.pdf', 'file_path' => 'work-intakes/test/cv.pdf',
            'source' => 'upload', 'status' => LeadDocument::STATUS_UNDER_REVIEW,
        ]);
        $protected = $case->documents()->create([
            'checklist_key' => 'svf', 'original_name' => 'VIF.pdf', 'file_path' => 'work-intakes/test/vif.pdf',
            'source' => 'upload', 'status' => LeadDocument::STATUS_SUBMITTED,
        ]);
        $url = "/portal/immigration/cases/{$case->id}/documents";
        $this->patch("{$url}/{$protected->id}/checklist", ['checklist_key' => 'transcript'])->assertSessionHasErrors('document');
        $this->patch("{$url}/{$approved->id}/checklist", ['checklist_key' => 'passport_pdf'])->assertSessionHasErrors('checklist_key');

        foreach ([[$approved, 'transcript'], [$pending, 'cv']] as [$document, $destination]) {
            $before = $document->fresh()->getRawOriginal();
            $this->patch("{$url}/{$document->id}/checklist", ['checklist_key' => $destination])->assertSessionHas('success');
            $after = $document->fresh()->getRawOriginal();
            $this->assertSame($destination, $after['checklist_key']);
            unset($before['checklist_key'], $before['updated_at'], $after['checklist_key'], $after['updated_at']);
            $this->assertSame($before, $after);
        }

        $this->patch("{$url}/{$pending->id}/checklist", ['checklist_key' => 'transcript'])->assertSessionHasErrors('checklist_key');
        $this->assertSame('cv', $pending->fresh()->checklist_key);
        $this->assertSame(3, $case->documents()->count());
        $this->assertFalse($case->documents()->where('checklist_key', 'passport_pdf')->exists());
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
