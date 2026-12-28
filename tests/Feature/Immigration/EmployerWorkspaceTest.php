<?php

namespace Tests\Feature\Immigration;

use App\Models\ActivityLog;
use App\Models\ImmigrationEmployer;
use App\Models\ImmigrationEmployerDocument;
use App\Models\ImmigrationJobCheck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EmployerWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/portal/immigration/employers';

    public function test_directory_shows_all_employers_and_job_checks_to_immigration_staff(): void
    {
        $this->withoutVite();
        $manager = User::factory()->create(['role' => 'immigration_manager']);
        $staff = User::factory()->create(['role' => 'immigration']);
        $other = User::factory()->create(['role' => 'immigration']);
        $employer = $this->employer('Sample Company');
        $hiddenEmployer = $this->employer('Another Company');
        $visible = $this->job($employer, $staff, 'Assigned cook');
        $hidden = $this->job($employer, $other, 'Restricted designer');
        $this->job($hiddenEmployer, $other, 'Restricted engineer');

        $this->actingAs($manager)->patch('/portal/immigration/employer-job-checks/employers/'.$employer->id, [
            'legal_name' => $employer->legal_name,
            'employer_identifier' => $employer->employer_identifier,
            'contact_name' => 'Sample employer contact',
            'contact_email' => 'employer@example.test',
            'stage' => 'endorsed',
            'internal_notes' => 'Reference verified by staff.',
        ])->assertSessionHasNoErrors();
        $this->actingAs($staff)->get(self::PATH)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('portal/immigration/EmployerDirectory')
            ->has('employers.data', 2)->where('employers.data.1.id', $employer->id)
            ->where('employers.data.1.job_checks_count', 2)->where('employers.data.1.stage', 'endorsed')
            ->where('canManage', false));
        $this->get(self::PATH.'?search=Another')->assertInertia(fn (Assert $page) => $page->has('employers.data', 1));
        $this->get(self::PATH.'/'.$employer->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('employer.contact_email', 'employer@example.test')
            ->has('jobChecks.data', 2)->where('jobChecks.data.1.id', $visible->id));
        $this->get(self::PATH.'/'.$hiddenEmployer->id)->assertOk();
        $this->get(self::PATH.'/job-checks/'.$hidden->id)->assertOk()->assertInertia(fn (Assert $page) => $page->where('canEditJobCheck', false)->etc());

        $this->actingAs($manager)->get(self::PATH.'/'.$employer->id)->assertInertia(fn (Assert $page) => $page->has('jobChecks.data', 2));
        $this->assertDatabaseHas('activity_logs', ['action' => 'immigration_employer.stage_changed', 'user_id' => $manager->id]);
    }

    public function test_document_picker_opens_an_eligible_job_check_without_issuing_or_emailing_documents(): void
    {
        $this->withoutVite();
        \Illuminate\Support\Facades\Mail::fake();
        $staff = User::factory()->create(['role' => 'immigration']);
        $other = User::factory()->create(['role' => 'immigration']);
        $manager = User::factory()->create(['role' => 'immigration_manager']);
        $employer = $this->employer('Open Employer');
        $eligible = $this->job($employer, $staff, 'Eligible Cook');
        $restricted = $this->job($employer, $other, 'Restricted Designer');
        $issued = $this->job($employer, $staff, 'Already Issued');
        $issued->engagements()->create(['snapshot' => ['issued_date' => '2026-12-09']]);
        $archived = $this->employer('Archived Employer');
        $archived->forceFill(['archived_at' => now()])->save();
        $archivedJob = $this->job($archived, $staff, 'Archived Cook');

        foreach (['engagement', 'invoice'] as $document) {
            $this->actingAs($staff)->get(self::PATH.'/documents/'.$document)->assertOk()->assertInertia(
                fn (Assert $page) => $page->component('portal/immigration/EmployerDocumentIndex')->where('section', $document)->etc());
            $this->get(self::PATH.'/job-checks?document='.$document)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('documentType', $document)->has('cases.data', 1)->where('cases.data.0.id', $eligible->id));
            $this->get(self::PATH.'/job-checks?document='.$document.'&search=Designer')->assertOk()->assertInertia(
                fn (Assert $page) => $page->has('cases.data', 0)->where('search', 'Designer'));
            $this->get(self::PATH.'/job-checks/'.$eligible->id.'?document='.$document)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('documentType', $document)->where('jobCheck.id', $eligible->id)->where('canEditJobCheck', true)->where('engagement', null));
            $this->get(self::PATH.'/job-checks/'.$restricted->id.'?document='.$document)->assertNotFound();
            $this->get(self::PATH.'/job-checks/'.$archivedJob->id.'?document='.$document)->assertNotFound();
            $this->get(self::PATH.'/job-checks/'.$issued->id.'?document='.$document)->assertOk()->assertInertia(
                fn (Assert $page) => $page->where('jobCheck.id', $issued->id)->has('engagement'));
            $this->actingAs($manager)->get(self::PATH.'/job-checks?document='.$document)->assertOk()->assertInertia(
                fn (Assert $page) => $page->has('cases.data', 2));
        }
        $this->get(self::PATH.'/job-checks')->assertOk()->assertInertia(
            fn (Assert $page) => $page->where('documentType', null)->has('cases.data', 4));
        $this->assertDatabaseCount('immigration_employer_engagements', 1);
        $this->assertDatabaseCount('immigration_employer_documents', 0);
        \Illuminate\Support\Facades\Mail::assertNothingSent();
    }

    public function test_employer_stages_preserve_existing_values_and_do_not_change_job_check_stages(): void
    {
        $this->withoutVite();
        $manager = User::factory()->create(['role' => 'immigration_manager']);
        $legacy = $this->employer('Legacy Employer');
        $legacy->update(['stage' => 'accredited']);
        $job = $this->job($legacy, $manager, 'Cook');
        $employers = '/portal/immigration/employer-job-checks/employers';
        $details = ['legal_name' => $legacy->legal_name, 'employer_identifier' => $legacy->employer_identifier];

        $this->actingAs($manager)->get(self::PATH)->assertInertia(fn (Assert $page) => $page
            ->where('employerStages.accredited', 'Accredited')
            ->where('employerStageOptions', ImmigrationEmployer::STAGES));
        $this->get(self::PATH.'/'.$legacy->id)->assertInertia(fn (Assert $page) => $page
            ->where('employerStageOptions.accredited', 'Accredited')
            ->missing('employerStageOptions.inactive'));
        $this->patch($employers.'/'.$legacy->id, $details + ['stage' => 'accredited'])->assertSessionHasNoErrors();
        $this->patch($employers.'/'.$legacy->id, $details + ['stage' => 'request_for_information'])->assertSessionHasNoErrors();
        $this->assertSame('request_for_information', $legacy->fresh()->stage);
        $this->assertSame('intake', $job->fresh()->stage);
        $this->patch($employers.'/'.$legacy->id, $details + ['stage' => 'accredited'])->assertSessionHasErrors('stage');
        $this->post($employers, ['legal_name' => 'New Employer', 'employer_identifier' => 'new-example'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('immigration_employers', ['employer_identifier' => 'new-example', 'stage' => 'for_assessment']);
        $this->post($employers, ['legal_name' => 'Invalid Employer', 'employer_identifier' => 'invalid-example', 'stage' => 'intake'])
            ->assertSessionHasErrors('stage');
    }

    public function test_employer_directory_counts_filters_referrals_and_archive_are_employer_scoped(): void
    {
        $this->withoutVite();
        $manager = User::factory()->create(['role' => 'immigration_manager']);
        $staff = User::factory()->create(['role' => 'immigration']);
        $education = User::factory()->create(['role' => 'education']);
        $first = $this->employer('Alpha Employer');
        $second = $this->employer('Beta Employer');
        $first->update(['stage' => 'endorsed', 'priority' => 'high']);
        $job = $this->job($first, $manager, 'Cook');
        $path = self::PATH.'/'.$first->id;

        $this->actingAs($staff)->patch($path.'/referral', ['referred_to' => $staff->id, 'expected_referred_to' => null])
            ->assertForbidden();
        $this->patch($path.'/archive', ['archived' => true])->assertForbidden();
        $this->actingAs($manager)->patch($path.'/referral', ['referred_to' => $education->id, 'expected_referred_to' => null])
            ->assertSessionHasErrors('referred_to');
        $this->patch($path.'/referral', ['referred_to' => $staff->id, 'expected_referred_to' => null])
            ->assertSessionHasNoErrors();
        $this->patch($path.'/referral', ['referred_to' => $manager->id, 'expected_referred_to' => null])
            ->assertSessionHasErrors('referred_to');
        $this->get(self::PATH."?search=employer&stage=endorsed&priority=high&assignment={$staff->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('directoryViewCounts.active', 1)->where('directoryViewCounts.archived', 0)
                ->where('employers.total', 1)->where('employers.data.0.id', $first->id));
        $this->get(self::PATH.'?assignment=unassigned')->assertInertia(fn (Assert $page) => $page
            ->where('employers.total', 1)->where('employers.data.0.id', $second->id));
        $this->actingAs($staff)->get(self::PATH.'?assignment=mine')->assertInertia(fn (Assert $page) => $page
            ->where('employers.total', 1)->where('employers.data.0.id', $first->id));
        $this->actingAs($manager);
        $this->get(self::PATH.'?stage=endorsed&priority=high')->assertInertia(fn (Assert $page) => $page
            ->where('directoryCounts.total', 2)
            ->where('directoryCounts.stages.endorsed', 1)
            ->where('directoryCounts.priorities.high', 1)
            ->where('directoryCounts.priorities.none', 1)
            ->has('employers.data', 1)
            ->where('employers.data.0.referrer.id', $staff->id));

        $this->patch($path.'/archive', ['archived' => true])->assertSessionHasNoErrors();
        $this->get(self::PATH)->assertInertia(fn (Assert $page) => $page->where('directoryCounts.total', 1)
            ->where('directoryCounts.priorities.high', 0)
            ->has('employers.data', 1)->where('employers.data.0.id', $second->id));
        $this->get(self::PATH."?view=archived&assignment={$staff->id}")->assertInertia(fn (Assert $page) => $page
            ->where('directoryViewCounts.active', 0)->where('directoryViewCounts.archived', 1)
            ->has('employers.data', 1)->where('employers.data.0.id', $first->id));
        $this->patch($path.'/archive', ['archived' => false])->assertSessionHasNoErrors();
        $this->assertNull($first->fresh()->archived_at);
        $this->assertSame($manager->id, $job->fresh()->assigned_to);
        $this->assertSame('intake', $job->fresh()->stage);
    }

    public function test_profile_tabs_keep_deep_links_and_limit_activity_to_employer_level_events(): void
    {
        $this->withoutVite();
        $staff = User::factory()->create(['role' => 'immigration']);
        $company = $this->employer('Profile Employer');
        $other = $this->employer('Different Employer');
        $path = self::PATH.'/'.$company->id;
        foreach ([
            ['stage_changed', ['employer_id' => $company->id]],
            ['document_uploaded', ['employer_id' => $company->id, 'job_check_id' => 12]],
            ['stage_changed', ['employer_id' => $other->id]],
        ] as [$event, $properties]) {
            ActivityLog::record('immigration_employer.'.$event, ['properties' => $properties]);
        }

        $this->actingAs($staff)->get($path.'?tab=activity')->assertInertia(fn (Assert $page) => $page
            ->where('profileTab', 'activity')->has('employerActivity', 1)
            ->where('employerActivity.0.action', 'immigration_employer.stage_changed')
            ->missing('employerActivity.0.properties')->where('canManage', false));
        foreach (['files' => 'documents', 'documents' => 'documents', 'edit' => 'company'] as $view => $tab) {
            $this->get($path.'?view='.$view)->assertInertia(fn (Assert $page) => $page->where('profileTab', $tab));
        }
    }

    public function test_employer_tracking_link_requires_the_matching_employer_or_immigration_staff(): void
    {
        $first = $this->employer('Alpha Employer');
        $second = $this->employer('Beta Employer');
        $address = '/portal/employer/track/'.$first->id;
        $owner = User::factory()->create(['role' => User::ROLE_EMPLOYER, 'immigration_employer_id' => $first->id]);
        $other = User::factory()->create(['role' => User::ROLE_EMPLOYER, 'immigration_employer_id' => $second->id]);
        $manager = User::factory()->create(['role' => 'immigration_manager']);

        $this->get($address)->assertRedirect(route('login'));
        $this->actingAs($owner)->get($address)->assertRedirect(route('employer-portal.dashboard'));
        $this->actingAs($other)->get($address)->assertNotFound();
        $this->actingAs($manager)->get($address)->assertRedirect(self::PATH.'/'.$first->id);
    }

    public function test_directory_sorts_by_name_workflow_stage_and_update_date_in_both_directions(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->create(['role' => 'immigration_manager']));
        $alpha = $this->employer('Alpha')->forceFill(['stage' => 'withdrawn', 'updated_at' => '2026-11-25 09:00:00']);
        $bravo = $this->employer('Bravo')->forceFill(['stage' => 'for_assessment', 'updated_at' => '2026-11-24 09:00:00']);
        $charlie = $this->employer('Charlie')->forceFill(['stage' => 'endorsed', 'updated_at' => '2026-11-26 09:00:00']);
        $delta = $this->employer('Delta')->forceFill(['stage' => null, 'updated_at' => '2026-11-23 09:00:00']);
        foreach ([$alpha, $bravo, $charlie, $delta] as $employer) {
            $employer->save();
        }

        foreach ([
            ['employer', 'asc', [$alpha, $bravo, $charlie, $delta]],
            ['employer', 'desc', [$delta, $charlie, $bravo, $alpha]],
            ['stage', 'asc', [$bravo, $charlie, $alpha, $delta]],
            ['stage', 'desc', [$alpha, $charlie, $bravo, $delta]],
            ['updated', 'asc', [$delta, $bravo, $alpha, $charlie]],
            ['updated', 'desc', [$charlie, $alpha, $bravo, $delta]],
        ] as [$column, $direction, $expected]) {
            $this->get(self::PATH."?sort={$column}&direction={$direction}")->assertOk()
                ->assertInertia(function (Assert $page) use ($column, $direction, $expected) {
                    $page->where('sortColumn', $column)->where('sortDirection', $direction)
                        ->has('employers.data', count($expected))
                        ->missing('employers.data.0.accreditation_document_count');
                    foreach ($expected as $position => $employer) {
                        $page->where("employers.data.{$position}.id", $employer->id);
                    }
                });
        }
        $this->getJson(self::PATH.'?sort=priority&direction=sideways')->assertUnprocessable()
            ->assertJsonValidationErrors(['sort', 'direction']);
    }

    public function test_employer_and_job_files_remain_private_in_lists_downloads_and_uploads(): void
    {
        $this->withoutVite();
        $disk = Storage::fake('employer_private');
        $manager = User::factory()->create(['role' => 'immigration_manager']);
        $staff = User::factory()->create(['role' => 'immigration']);
        $other = User::factory()->create(['role' => 'immigration']);
        $external = User::factory()->create(['role' => 'lead', 'portal_access' => ['immigration']]);
        $company = $this->employer('Synthetic Employer');
        $job = $this->job($company, $staff, 'Chef');
        $otherJob = $this->job($company, $other, 'Manager');
        $jobDocuments = '/portal/immigration/employer-job-checks/'.$job->id.'/documents';
        $accreditation = self::PATH.'/'.$company->id.'/documents';
        $pdf = fn ($name) => UploadedFile::fake()->create($name, 5, 'application/pdf');

        $this->actingAs($staff)->post($accreditation, ['category' => 'accreditation', 'file' => $pdf('certificate.pdf')])->assertForbidden();
        $this->actingAs($manager)->post($accreditation, ['category' => 'accreditation', 'file' => $pdf('certificate.pdf')])->assertSessionHasNoErrors();
        $this->actingAs($staff)->post($jobDocuments, ['category' => 'inz1279', 'file' => $pdf('authorization.pdf')])->assertSessionHasNoErrors();
        $this->post($jobDocuments, ['category' => 'accreditation', 'file' => $pdf('wrong-scope.pdf')])->assertSessionHasErrors('category');
        $this->post($jobDocuments, ['category' => 'inz1279', 'file' => UploadedFile::fake()->create('unapproved.exe')])->assertSessionHasErrors('file');
        $this->post('/portal/immigration/employer-job-checks/'.$otherJob->id.'/documents', [
            'category' => 'inz1279', 'file' => $pdf('restricted.pdf'),
        ])->assertNotFound();
        $form = ImmigrationEmployerDocument::where('category', 'inz1279')->sole();
        $disk->assertExists($form->storage_path);
        $download = self::PATH.'/files/'.$form->id;

        $this->get(self::PATH.'/documents/inz-forms')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('documents.data', 1)->where('documents.data.0.id', $form->id)
            ->where('documents.data.0.job_check.role_title', 'Chef')
            ->missing('documents.data.0.storage_path'));
        $this->get($download)->assertDownload('authorization.pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($other)->get($download)->assertNotFound();
        $this->get(self::PATH.'/documents/inz-forms')->assertInertia(fn (Assert $page) => $page->has('documents.data', 0));
        $this->actingAs($external)->get($download)->assertForbidden();
        $this->get(self::PATH)->assertForbidden();

        $job->update(['assigned_to' => $other->id]);
        $this->actingAs($staff)->get($download)->assertNotFound();
        $this->actingAs($other)->get($download)->assertDownload('authorization.pdf');
        $this->assertSame(2, ActivityLog::where('action', 'immigration_employer.document_uploaded')->count());
        $this->assertSame(2, ImmigrationEmployerDocument::count());
    }

    private function employer(string $name): ImmigrationEmployer
    {
        return ImmigrationEmployer::create(['legal_name' => $name, 'employer_identifier' => $name]);
    }

    public function test_employer_fee_draft_charges_gst_on_the_professional_fee_only(): void
    {
        $this->withoutVite();
        $staff = User::factory()->create(['role' => 'immigration']);
        $other = User::factory()->create(['role' => 'immigration']);
        $job = $this->job($this->employer('Fee Example'), $staff, 'Butcher');
        $pricingUrl = '/portal/immigration/employer-job-checks/'.$job->id.'/engagement-pricing';
        $fees = ['professional_fee' => '800.00', 'inz_fee' => '735.00', 'advertising_fee' => '180.00', 'include_gst' => true];

        $this->actingAs($other)->patch($pricingUrl, $fees)->assertNotFound();
        $this->actingAs($staff)->patch($pricingUrl, ['professional_fee' => '800.005'] + $fees)->assertSessionHasErrors('professional_fee');
        $this->patch($pricingUrl, $fees)->assertSessionHasNoErrors();
        $this->get(self::PATH.'/job-checks/'.$job->id)->assertInertia(fn (Assert $page) => $page
            ->where('engagementTotals.subtotal_cents', 171500)->where('engagementTotals.gst_cents', 12000)
            ->where('engagementTotals.total_cents', 183500)->etc());
        $this->patch($pricingUrl, ['include_gst' => false] + $fees)->assertSessionHasNoErrors();
        $this->assertSame(['subtotal_cents' => 171500, 'gst_cents' => 0, 'total_cents' => 171500], $job->fresh()->engagementTotals());
        $this->assertSame([], $job->fresh()->details);
    }

    private function job(ImmigrationEmployer $employer, User $user, string $title): ImmigrationJobCheck
    {
        return $employer->jobChecks()->create(['assigned_to' => $user->id, 'role_title' => $title, 'stage' => 'intake', 'details' => []]);
    }
}
