<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UnifiedCrmContactProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_contact_avatar_uses_only_the_applicants_current_photo_and_does_not_open_a_case(): void
    {
        $this->app['env'] = 'production';
        Http::preventStrayRequests();
        Storage::fake('local');
        $staff = User::factory()->create(['role' => 'admin']);
        $lead = new Lead(['first_name' => 'Test', 'last_name' => 'Applicant']);
        $lead->forceFill(['is_immigration_case' => true])->saveQuietly();
        $other = new Lead(['first_name' => 'Other', 'last_name' => 'Applicant']);
        $other->saveQuietly();
        $upload = function (array $attrs = []) use ($lead) {
            $doc = $lead->documents()->make($attrs + [
                'original_name' => 'photo.jpg', 'file_path' => 'private/photo.jpg', 'mime' => 'image/jpeg',
                'checklist_key' => 'face_image', 'status' => LeadDocument::STATUS_SUBMITTED,
            ]);
            $doc->saveQuietly();

            return $doc;
        };
        $old = $upload();
        $photo = $upload(['checklist_key' => 'face_image_jpg']);
        $upload(['status' => LeadDocument::STATUS_REJECTED]);
        $upload(['mime' => 'application/pdf']);
        $upload(['checklist_key' => 'passport']);
        $child = \Illuminate\Support\Facades\DB::table('case_dependents')->insertGetId(['lead_id' => $lead->id]);
        $upload(['dependent_id' => $child]);
        Storage::disk('local')->put('private/photo.jpg', UploadedFile::fake()->image('photo.jpg', 30, 50)->get());
        $url = "/portal/unified-crm/contacts/{$lead->id}/avatar/{$photo->id}";
        $this->actingAs($staff)->getJson('/portal/unified-crm/data')->assertOk()
            ->assertJsonPath('people.0.avatarUrl', $url)->assertJsonPath('people.1.avatarUrl', null)
            ->assertDontSee('private/photo.jpg');
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertDatabaseCount('case_views', 0);
        $this->get("/portal/unified-crm/contacts/{$other->id}/avatar/{$photo->id}")->assertNotFound();
        $this->get("/portal/unified-crm/contacts/{$lead->id}/avatar/{$old->id}")->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'sales']))->get($url)->assertForbidden();
        $photo->forceFill(['status' => LeadDocument::STATUS_REJECTED])->saveQuietly();
        $this->actingAs($staff)->get($url)->assertNotFound();
    }

    public function test_new_crm_proposal_and_agreement_enter_verification_for_the_current_contact_only(): void
    {
        $this->app['env'] = 'local';
        \Illuminate\Support\Facades\Mail::fake();
        $staff = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $this->actingAs($staff)->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $program = \App\Models\Program::create(['title' => 'Applied Management', 'level' => 7,
            'category' => 'bachelors', 'status' => 'published']);
        $lead = new Lead(['first_name' => 'Test', 'last_name' => 'Contact']);
        $lead->forceFill(['proposed_program_ids' => [$program->id], 'preferred_program_id' => $program->id,
            'proposed_program_meta' => [88 => ['status' => 'verified']]])->saveQuietly();
        $path = '/portal/unified-crm/contacts/'.$lead->id.'/proposals';
        $response = $this->getJson($path)->assertOk()->assertJsonPath('hasShortlist', true);
        $proposal = ['kind' => 'proposal', 'revision' => $response->json('revision'),
            'program_ids' => [$program->id], 'reasons' => [$program->id => 'Good fit']];
        $this->postJson($path, $proposal)->assertUnprocessable();
        $proposal['replace'] = true;
        $this->postJson($path, ['program_ids' => [999999]] + $proposal)->assertUnprocessable();
        $this->postJson($path, ['program_ids' => array_fill(0, 6, $program->id)] + $proposal)->assertUnprocessable();
        $response = $this->postJson($path, $proposal)->assertOk()->assertJsonCount(2, 'proposals')
            ->assertJsonPath('proposals.0.status', 'pending')
            ->assertJsonPath('proposals.0.programs.0.reason', 'Good fit')
            ->assertJsonPath('proposals.1.programs.0.chosen', true);
        $this->assertNull($lead->refresh()->preferred_program_id);
        $this->assertNull($lead->proposed_program_meta);
        $this->assertSame($staff->id, $lead->proposal_review['submitted_by']);
        $this->postJson($path, $proposal)->assertConflict();
        $agreement = ['kind' => 'agreement', 'revision' => $response->json('revision'), 'mode' => 'single',
            'template' => 'english_engagement', 'fees' => ['english_review' => 13500, 'pte_exam' => 240]];
        $this->postJson($path, ['template' => 'unknown'] + $agreement)->assertUnprocessable();
        $this->postJson($path, ['fees' => ['english_review' => -1]] + $agreement)->assertUnprocessable();
        $response = $this->postJson($path, $agreement)->assertOk()->assertJsonPath('agreementInReview', true)
            ->assertJsonPath('agreements.0.status', 'pending')->assertJsonPath('agreements.0.total', 13500);
        $this->assertSame(240, $lead->refresh()->consultancy_review['overrides']['pte_fee']);
        $this->assertSame($staff->id, $lead->consultancy_review['submitted_by']);
        $this->assertSame(0, $lead->documents()->count());
        $this->postJson($path, ['revision' => $response->json('revision')] + $agreement)->assertConflict();
        \Illuminate\Support\Facades\Mail::assertNothingOutgoing();
        $this->app['env'] = 'production';
        config(['services.unified_crm.enabled' => false]);
        $this->postJson($path, $agreement)->assertNotFound();
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_crm_review_checks_permissions_and_issues_once_without_email(): void
    {
        ini_set('memory_limit', '256M');
        $this->app['env'] = 'local';
        Storage::fake('local');
        \Illuminate\Support\Facades\Mail::fake();
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $this->actingAs($user)->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $program = \App\Models\Program::create(['title' => 'Applied Management', 'level' => 7,
            'category' => 'bachelors', 'status' => 'published']);
        $lead = Lead::create(['first_name' => 'Review', 'last_name' => 'Test', 'email' => 'review@example.test']);
        app(\App\Services\StudyProposalSubmission::class)->save($lead, ['program_ids' => [$program->id]], $user->id);
        \App\Services\ConsultancyReviewService::submit($lead, 'consultancy_std_100', [], $user->id);
        $lead->forceFill(['is_student' => true, 'is_immigration_case' => true])->saveQuietly();
        $path = '/portal/unified-crm/contacts/'.$lead->id.'/proposals';
        $p = $path.'/proposal/review';
        $a = $path.'/agreement/review';
        $initial = $this->getJson($path)->assertOk()->assertJsonPath('proposals.0.reviewKind', 'proposal')
            ->assertJsonPath('agreements.0.fees.0.amount', 100000)->json('revision');
        $change = ['key' => 'review', 'revision' => $initial, 'previous' => ['Education', 'Immigration'], 'services' => ['Education']];
        $initial = $this->postJson($path.'/services', $change)->assertOk()->assertJsonPath('agreements.0.services', ['Education'])->json('revision');
        $input = ['action' => 'approve', 'revision' => $initial];
        $this->postJson($p, $input)->assertUnprocessable();
        $this->postJson($p, $input + ['confirmed' => true, 'send_email' => true])->assertUnprocessable();
        config(['modules.restricted.program_verification.admin_default' => false]);
        $this->postJson($a, $input + ['confirmed' => true])->assertForbidden();
        $this->getJson($path)->assertJsonMissingPath('agreements.0.reviewKind');
        config(['modules.restricted.program_verification.admin_default' => true]);
        $rev = $this->postJson($p, ['action' => 'changes', 'revision' => $initial, 'message' => 'Check intake'])
            ->assertOk()->assertJsonPath('proposals.0.changeRequest', 'Check intake')->json('revision');
        $this->postJson($p, $input + ['confirmed' => true])->assertConflict();
        $rev = $this->postJson($p, ['action' => 'verify', 'revision' => $rev])->assertOk()
            ->assertJsonPath('proposals.0.status', 'verified')->assertJsonPath('activity.title', 'Proposal verified')->json('revision');
        $rev = $this->postJson($p, ['action' => 'approve', 'confirmed' => true, 'revision' => $rev])->assertOk()
            ->assertJsonPath('proposals.0.status', 'approved')->assertJsonMissingPath('proposals.0.reviewKind')->json('revision');
        $this->assertTrue($lead->refresh()->proposalIsLive());
        $this->assertFalse($lead->proposal_review['emailed']);
        $input = ['action' => 'approve', 'confirmed' => true, 'revision' => $rev];
        $this->postJson($a, $input)->assertOk()->assertJsonPath('agreements.0.status', 'approved')
            ->assertJsonPath('agreements.0.signatureStatus', 'awaiting_signature')
            ->assertJsonPath('agreements.0.services', ['Education'])
            ->assertJsonMissingPath('agreements.0.reviewKind')->assertJsonCount(1, 'agreements');
        $this->postJson($a, $input)->assertConflict();
        $this->assertSame($user->id, $lead->refresh()->consultancy_review['approved_by']);
        $this->assertFalse($lead->consultancy_review['emailed']);
        Storage::disk('local')->assertExists($lead->documents()->sole()->file_path);
        $events = collect(app(\App\Services\UnifiedCrmLeadActivity::class)->history([$lead->id], true)[$lead->id]);
        $this->assertSame(1, $events->where('title', 'Agreement approved')->count());
        $other = Lead::create(['first_name' => 'Other', 'last_name' => 'Contact']);
        $program->update(['title' => 'New title']);
        foreach (['Agreement approved', 'Proposal approved'] as $title) {
            $event = $events->firstWhere('title', $title);
            $this->assertTrue($event['noEmail']);
            $url = $event['approvalPdfUrl'];
            $this->get(str_replace('/contacts/'.$lead->id.'/', '/contacts/'.$other->id.'/', $url))->assertNotFound();
            $file = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf')->baseResponse->getFile();
            if ($title === 'Agreement approved') {
                $this->assertSame(Storage::disk('local')->get($lead->documents()->sole()->file_path), file_get_contents($file->getPathname()));
            } else {
                $text = (new \Smalot\PdfParser\Parser)->parseFile($file->getPathname())->getText();
                $this->assertStringContainsString('Applied Management', $text);
                $this->assertStringNotContainsString('DRAFT', $text);
            }
        }
        $this->assertSame($user->name, $events->firstWhere('title', 'Proposal verified')['actor']);
        $this->assertSame('Verified', $events->firstWhere('title', 'Proposal approved')['changes'][0]['old']);
        \Illuminate\Support\Facades\Mail::assertNothingOutgoing();
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_preview_uses_the_contact_version_and_prefers_the_stored_signed_pdf_without_writes(): void
    {
        $this->app['env'] = 'local';
        Storage::fake('local');
        $staff = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $this->actingAs($staff);
        $program = \App\Models\Program::create(['title' => 'Applied Management', 'level' => 7,
            'category' => 'bachelors', 'status' => 'published']);
        $lead = new Lead(['first_name' => 'Sample', 'last_name' => 'Contact']);
        $lead->forceFill(['proposed_program_ids' => [$program->id],
            'consultancy_review' => ['scenario' => 'consultancy_std_150', 'status' => 'pending']])->saveQuietly();
        $version = $lead->proposals()->create(['program_ids' => [$program->id]]);
        $agreement = $lead->agreements()->create(['generated_by_user_id' => $staff->id,
            'title' => 'Test', 'content_rendered' => 'Example', 'status' => 'draft']);
        $path = '/portal/unified-crm/contacts/'.$lead->id.'/proposals/';
        // Dompdf embeds the full logo and fonts for four requests in one PHP process.
        ini_set('memory_limit', '256M');
        foreach (['current', 'proposal-'.$version->id, 'agreement-'.$agreement->id, 'review'] as $record) {
            $response = $this->get($path.$record.'/preview')->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF-', $response->getContent());
        }
        $this->assertSame('draft', $agreement->fresh()->status);
        $this->assertSame(0, $lead->documents()->count());
        $records = app(\App\Services\UnifiedCrmProposals::class);
        $agreement->update(['status' => 'viewed']);
        $this->assertSame('awaiting_signature', $records->agreements($lead)[0]['signatureStatus']);
        $agreement->update(['status' => 'signed', 'signed_at' => now(), 'signer_name' => 'Sample Contact']);
        $this->assertFalse($records->agreements($lead)[0]['hasSignedPdf']);
        $this->get($path.'agreement-'.$agreement->id.'/preview')->assertNotFound();
        $agreement->forceFill(['signed_pdf_path' => 'signed.pdf', 'pdf_path' => 'original.pdf'])->save();
        Storage::disk('local')->put('signed.pdf', '%PDF-signed');
        Storage::disk('local')->put('original.pdf', '%PDF-original');
        $this->assertTrue($records->agreements($lead)[0]['hasSignedPdf']);
        $events = collect(app(\App\Services\UnifiedCrmLeadActivity::class)->history([$lead->id], true)[$lead->id]);
        $event = $events->where('title', 'Agreement signed')->sole();
        $this->assertSame('Sample Contact', $event['actor']);
        $this->assertSame('Test', $event['recordName']);
        $this->assertSame($path.'signed-agreement-'.$agreement->id.'/preview', $event['signedPdfUrl']);
        $signed = $this->get($event['signedPdfUrl'])->assertOk();
        $this->assertSame('%PDF-signed', file_get_contents($signed->baseResponse->getFile()->getPathname()));
        $response = $this->get($path.'agreement-'.$agreement->id.'/preview')->assertOk();
        $this->assertSame('%PDF-signed', file_get_contents($response->baseResponse->getFile()->getPathname()));
        $other = Lead::create(['first_name' => 'Other', 'last_name' => 'Contact']);
        foreach (['proposal-'.$version->id, 'agreement-'.$agreement->id, 'signed-agreement-'.$agreement->id] as $record) {
            $this->get('/portal/unified-crm/contacts/'.$other->id.'/proposals/'.$record.'/preview')->assertNotFound();
        }
        $this->app['env'] = 'production';
        config(['services.unified_crm.enabled' => false]);
        $this->get($path.'current/preview')->assertNotFound();
    }

    public function test_one_signed_agreement_can_have_several_service_links(): void
    {
        $this->app['env'] = 'local';
        $staff = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($staff)->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $lead = Lead::create(['first_name' => 'Multi', 'last_name' => 'Service']);
        $lead->forceFill(['is_student' => true, 'is_immigration_case' => true])->saveQuietly();
        $record = $lead->agreements()->create(['title' => 'Immigration agreement', 'generated_by_user_id' => $staff->id,
            'content_rendered' => 'Original', 'status' => 'signed', 'signed_at' => now(), 'signed_pdf_path' => 'sample.pdf']);
        $path = '/portal/unified-crm/contacts/'.$lead->id.'/proposals';
        $data = $this->getJson($path)->assertOk()->json();
        $input = ['key' => 'agreement-'.$record->id, 'previous' => ['Immigration'],
            'revision' => $data['revision'], 'services' => ['Education', 'Immigration']];
        foreach ([['Education','Education'], ['English'], ['Shared','Immigration'], []] as $invalid) {
            $this->postJson($path.'/services', ['services' => $invalid] + $input)->assertUnprocessable();
        }
        $this->postJson($path.'/services', ['key' => 'agreement-999'] + $input)->assertNotFound();
        $this->postJson($path.'/services', $input)->assertOk()->assertJsonCount(1, 'agreements');
        $this->getJson($path)->assertJsonPath('agreements.0.services', $input['services'])->assertJsonPath('agreements.0.status', 'signed');
        $this->postJson($path.'/services', $input)->assertConflict();
        $this->assertSame('sample.pdf', $record->fresh()->signed_pdf_path);
        $this->assertSame(1, $lead->agreements()->count());
        $events = app(\App\Services\UnifiedCrmLeadActivity::class)->history([$lead->id], true);
        $this->assertSame('Education, Immigration', collect($events[$lead->id])->where('title', 'Agreement services updated')->sole()['changes'][0]['new']);
    }

    public function test_proposals_and_agreements_are_scoped_to_the_contact_and_exclude_signing_credentials(): void
    {
        $this->app['env'] = 'local';
        $staff = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $this->actingAs($staff);
        $program = \App\Models\Program::create([
            'title' => 'Applied Management', 'institution' => 'Summit Polytechnic', 'level' => 7,
            'category' => 'bachelors', 'status' => 'published',
        ]);
        $lead = new Lead(['first_name' => 'Sample', 'last_name' => 'Contact']);
        $lead->forceFill([
            'proposed_program_ids' => [$program->id], 'preferred_program_id' => $program->id,
            'proposal_review' => ['status' => 'approved'],
            'consultancy_review' => ['scenario' => 'consultancy_std_150', 'status' => 'pending'],
        ])->saveQuietly();
        $lead->proposals()->create(['program_ids' => [999999], 'created_by' => $staff->id]);
        $lead->proposals()->create(['program_ids' => [$program->id], 'created_by' => $staff->id]);
        $path = '/portal/unified-crm/contacts/'.$lead->id.'/proposals';
        $this->getJson($path)->assertOk()->assertJsonCount(2, 'proposals')
            ->assertJsonPath('proposals.0.programs.0.chosen', true)
            ->assertJsonPath('proposals.0.programs.0.title', 'Applied Management')
            ->assertJsonPath('proposals.1.status', 'archived')
            ->assertJsonPath('agreements.0.status', 'pending');
        $lead->forceFill(['consultancy_review' => ['scenario' => 'consultancy_std_150', 'status' => 'approved']])->saveQuietly();
        $doc = $lead->documents()->make(['original_name' => 'Contract.pdf', 'file_path' => 'test/contract.pdf',
            'source' => 'generated', 'source_variant' => 'consultancy:std_150:single', 'checklist_key' => 'agree.consultancy']);
        $doc->saveQuietly();
        $template = \App\Models\AgreementTemplate::create(['name' => 'Sample', 'body' => 'Example']);
        $lead->agreements()->create([
            'agreement_template_id' => $template->id, 'generated_by_user_id' => $staff->id,
            'title' => 'Service agreement', 'content_rendered' => 'Example', 'status' => 'signed',
            'tracker_signing_token' => 'secret-test-token',
        ]);
        $this->getJson($path)->assertOk()->assertJsonCount(2, 'agreements')
            ->assertJsonFragment(['status' => 'sent', 'documentId' => $doc->id])
            ->assertJsonFragment(['status' => 'signed'])->assertDontSee('secret-test-token');
        $other = Lead::create(['first_name' => 'Other', 'last_name' => 'Contact']);
        $this->getJson('/portal/unified-crm/contacts/'.$other->id.'/proposals')->assertOk()
            ->assertJsonPath('agreements', [])->assertJsonPath('proposals', []);
        $this->app['env'] = 'production';
        config(['services.unified_crm.enabled' => false]);
        $this->getJson($path)->assertNotFound();
    }

    public function test_assessment_saves_on_the_existing_lead_and_keeps_private_values_out_of_crm_data(): void
    {
        $this->app['env'] = 'local';
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]))
            ->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');

        $lead = new Lead([
            'first_name' => 'Sample', 'last_name' => 'Contact', 'dob' => '1999-07-22',
            'citizenship' => 'New Zealand', 'residence_city' => 'Wellington',
            'has_passport' => 'No', 'passport_number' => 'EXAMPLE-4321',
        ]);
        $lead->saveQuietly();
        $contact = '/portal/unified-crm/contacts/'.$lead->id;
        $path = $contact.'/assessment';

        $this->getJson($contact.'/personal-information')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('fields.dob', '1999-07-22')
            ->assertJsonPath('fields.residence_city', 'Wellington')
            ->assertJsonMissingPath('fields.passport_number')
            ->assertJsonMissingPath('fields.has_children');

        $before = $this->getJson($path)->assertOk()
            ->assertJsonPath('fields.has_passport', false)
            ->assertJsonPath('fields.passport_number', '•••• 4321')
            ->assertDontSee('EXAMPLE-4321');
        $this->getJson($path.'?edit=1')->assertOk()->assertJsonPath('fields.passport_number', 'EXAMPLE-4321');
        $version = $before->json('version');

        $this->postJson($path, ['version' => $version, 'fields' => ['has_health_disclosure' => true]])
            ->assertUnprocessable()->assertJsonValidationErrors('fields.health_disclosure_notes');

        $saved = $this->postJson($path, [
            'version' => $version,
            'fields' => [
                'has_passport' => true, 'passport_number' => 'EXAMPLE-7654', 'passport_expiry' => '2035-04-13',
                'has_children' => true, 'number_of_children' => 2,
                'has_health_disclosure' => true, 'health_disclosure_notes' => 'Example private health note.',
                'has_character_disclosure' => true, 'character_disclosure_notes' => 'Example private character note.',
                'first_name' => 'Unexpected',
            ],
        ])->assertOk()
            ->assertJsonPath('fields.passport_number', '•••• 7654')
            ->assertJsonPath('activity.title', 'Assessment updated')
            ->assertJsonPath('activity.changes', []);
        $lead->refresh();
        $this->assertSame('Sample', $lead->first_name);
        $this->assertSame('EXAMPLE-7654', $lead->passport_number);
        $this->assertNotSame('EXAMPLE-7654', $lead->getRawOriginal('passport_number'));
        $this->assertSame('2035-04-13', $lead->passport_expiry->toDateString());
        $this->assertEquals(2, $lead->number_of_children);
        $this->assertSame('Example private health note.', $lead->health_disclosure_notes);
        $this->assertSame('Example private character note.', $lead->character_disclosure_notes);

        $this->postJson($path, ['version' => $version, 'fields' => ['has_children' => false]])->assertConflict();
        $this->postJson($path, ['version' => $saved->json('version'), 'fields' => ['passport_number' => 'EXAMPLE-7654']])
            ->assertOk()->assertJsonPath('activity', null);
        $log = ActivityLog::where('action', 'lead.crm_assessment_updated')->sole();
        $this->assertNull($log->changes);
        $this->assertNull($log->properties);
        $this->getJson('/portal/unified-crm/data')->assertOk()
            ->assertJsonPath('canAccessContactProfile', true)
            ->assertJsonPath('people.0.version', $saved->json('version'))
            ->assertJsonPath('leadActivity.'.$lead->id.'.0.id', $saved->json('activity.id'))
            ->assertDontSee('passport_number')
            ->assertDontSee('Example private')
            ->assertDontSee('1999-07-22');
    }

    public function test_personal_edits_update_identity_and_residence_on_the_same_lead(): void
    {
        $this->app['env'] = 'local';
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]))
            ->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');

        $lead = new Lead([
            'first_name' => 'Sample', 'last_name' => 'Contact', 'passport_number' => 'FIXTURE-4321',
            'email' => 'sample@example.test', 'residence_address_line_2' => 'Unit 3',
        ]);
        $lead->saveQuietly();
        $path = '/portal/unified-crm/contacts/'.$lead->id.'/personal-information';
        $version = $this->getJson($path)->assertOk()->json('version');

        $this->postJson($path, ['version' => $version, 'fields' => ['dob' => '2099-07-22']])
            ->assertUnprocessable()->assertJsonValidationErrors('fields.dob');
        $this->postJson($path, ['version' => $version, 'fields' => ['passport_number' => 'OUT-OF-SCOPE']])
            ->assertUnprocessable()->assertJsonValidationErrors('fields');

        $response = $this->postJson($path, [
            'version' => $version,
            'fields' => [
                'first_name' => 'Edited', 'last_name' => null, 'dob' => '1999-07-22',
                'residence_address_line_1' => 'Example test address', 'residence_address_line_2' => null,
                'residence_country' => 'New Zealand',
            ],
        ])->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('previousVersion', $version)
            ->assertJsonPath('name', 'Edited')
            ->assertJsonPath('fields.residence_address_line_2', null)
            ->assertJsonPath('activity.title', 'Personal information updated');

        $lead->refresh();
        $this->assertSame('Edited', $lead->first_name);
        $this->assertSame('', $lead->last_name);
        $this->assertSame('Example test address', $lead->residence_address_line_1);
        $this->assertSame('New Zealand', $lead->residence_country);
        $this->assertSame('sample@example.test', $lead->email);
        $this->assertSame('FIXTURE-4321', $lead->passport_number);
        $this->postJson($path, ['version' => $version, 'fields' => ['first_name' => 'Stale']])->assertConflict();

        $this->getJson('/portal/unified-crm/data')->assertOk()
            ->assertJsonPath('people.0.name', 'Edited')
            ->assertJsonPath('people.0.details.country', 'New Zealand')
            ->assertJsonPath('people.0.version', $response->json('version'))
            ->assertJsonPath('leadActivity.'.$lead->id.'.0.title', 'Personal information updated')
            ->assertDontSee('Example test address')
            ->assertDontSee('1999-07-22');
    }

    public function test_document_reviews_preserve_existing_data_and_record_scoped_history(): void
    {
        $this->app['env'] = 'local';
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $this->actingAs($admin)->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $lead = Lead::create(['first_name' => 'Sample', 'last_name' => 'Contact',
            'custom_documents' => [['key' => 'custom.one', 'name' => 'Extra', 'section' => 'Personal Documents']],
            'document_checklist' => ['pers.passport' => ['notes' => 'Retain this note']],
        ]);
        $base = '/portal/unified-crm/contacts/'.$lead->id;
        $path = $base.'/documents';
        $this->getJson($base.'/files')->assertOk()->assertJsonCount(1, 'sections')
            ->assertJsonCount(4, 'sections.0.items');
        $data = ['kind' => 'item', 'key' => 'pers.passport', 'previous' => null, 'status' => 'under_review'];
        $this->postJson($path, ['key' => 'agree.proposal'] + $data)->assertUnprocessable();
        $this->postJson($path, ['status' => 'verified'] + $data)->assertUnprocessable();
        $file = $lead->documents()->make(['original_name' => 'Copy.pdf', 'file_path' => 'crm/a.pdf', 'source_variant' => 'crm-upload']);
        $file->saveQuietly();
        $link = ['kind' => 'link', 'file' => $file->id, 'status' => null] + $data;
        $this->postJson($path, $link)->assertOk()->assertJsonPath('activity.changes.1.new', 'Submitted');
        $this->postJson($path, $link)->assertUnprocessable();
        $this->postJson($path, $data)->assertOk()->assertJsonPath('activity.actor', $admin->name)
            ->assertJsonPath('activity.checklistKey', 'pers.passport')
            ->assertJsonPath('activity.changes.0.old', 'Submitted')->assertJsonPath('activity.changes.0.new', 'Under Review');
        $this->postJson($path, $data)->assertConflict();
        $this->postJson($path, ['previous' => 'under_review'] + $data)->assertOk()->assertJsonPath('activity', null);
        $this->postJson($path, ['kind' => 'section', 'key' => 'personal', 'previous' => 'pending', 'status' => 'verified'])
            ->assertOk()->assertJsonPath('activity.changes.0.new', 'Verified');
        $this->assertSame($admin->id, $lead->refresh()->section_verifications['personal']['verified_by_id']);
        $this->assertSame('Retain this note', $lead->document_checklist['pers.passport']['notes']);
        $history = app(\App\Services\UnifiedCrmLeadActivity::class);
        $events = $history->history([$lead->id], true)[$lead->id];
        $this->assertCount(3, $events);
        $this->assertArrayNotHasKey('checklistKey', $events[0]);
        $this->assertSame('pers.passport', $events[1]['checklistKey']);
        $this->assertEmpty($history->history([$lead->id], false)[$lead->id] ?? []);
        $this->postJson($path, ['previous' => 'under_review', 'status' => null] + $data)
            ->assertOk()->assertJsonPath('activity.changes.0.new', 'Submitted');
        $this->postJson($base.'/files/'.$file->id, ['action' => 'delete'])->assertOk()
            ->assertJsonPath('activity.changes.0.new', 'Pending');
        $this->actingAs(User::factory()->create(['role' => 'sales', 'is_active' => true]))
            ->postJson($path, $data)->assertForbidden();
    }

    public function test_one_file_supports_separate_requirement_reviews_on_its_own_contact(): void
    {
        $this->app['env'] = 'local';
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]))
            ->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $lead = Lead::create(['first_name' => 'Example', 'last_name' => 'Contact', 'is_student' => true,
            'document_checklist' => ['acad.transcript' => ['status' => 'accepted']],
        ]);
        $other = Lead::create(['first_name' => 'Another', 'last_name' => 'Contact', 'is_student' => true]);
        $file = $lead->documents()->make(['original_name' => 'Transcript.pdf', 'file_path' => 'test/one.pdf',
            'source_variant' => 'crm-preview:education', 'checklist_key' => 'acad.transcript',
            'status' => LeadDocument::STATUS_SUBMITTED]);
        $file->saveQuietly();
        $base = '/portal/unified-crm/contacts/'.$lead->id;
        $path = $base.'/documents';
        $link = ['kind' => 'link', 'file' => $file->id, 'key' => 'add.other_certs', 'status' => null, 'previous' => null];
        $this->postJson('/portal/unified-crm/contacts/'.$other->id.'/documents', $link)->assertNotFound();
        $this->postJson($path, $link)->assertOk()->assertJsonCount(1, 'files')
            ->assertJsonPath('files.0.checklistKeys', ['acad.transcript', 'add.other_certs'])
            ->assertJsonPath('requirementNames', ['acad.transcript' => 'Official Transcript of Records (TOR)', 'add.other_certs' => 'Other Relevant Certificates'])
            ->assertJsonPath('activity.changes.1.new', 'Submitted');
        $this->postJson($path, $link)->assertUnprocessable();
        $review = ['kind' => 'item', 'key' => 'add.other_certs', 'previous' => null, 'status' => 'under_review'];
        $this->postJson($path, $review)->assertOk()->assertJsonPath('activity.changes.0.old', 'Submitted')
            ->assertJsonPath('activity.changes.0.new', 'Under Review');
        $this->getJson($base.'/files')->assertOk()->assertJsonCount(1, 'files')
            ->assertJsonPath('files.0.checklistKeys', ['acad.transcript', 'add.other_certs']);
        $this->assertSame('accepted', $lead->refresh()->document_checklist['acad.transcript']['status']);
        $this->assertSame('under_review', $lead->document_checklist['add.other_certs']['status']);
        $this->assertSame('acad.transcript', $file->refresh()->checklist_key);
        $this->assertSame(LeadDocument::STATUS_SUBMITTED, $file->status);
        $this->postJson($path, ['previous' => 'under_review', 'status' => null] + $review)->assertOk()
            ->assertJsonPath('activity.changes.0.new', 'Submitted');
        $this->postJson($base.'/files/'.$file->id, ['action' => 'delete'])->assertOk()
            ->assertJsonPath('activity.changes.0.label', 'Other Relevant Certificates')
            ->assertJsonPath('activity.changes.0.new', 'Pending');
        $this->assertDatabaseMissing('crm_document_links', ['document_id' => $file->id]);
    }

    public function test_unlink_keeps_files_and_other_reviews_and_only_resets_the_last_attachment(): void
    {
        $this->app['env'] = 'local';
        Storage::fake('local');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $this->actingAs($admin)->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $lead = Lead::create(['first_name' => 'Sample', 'last_name' => 'Contact', 'is_student' => true,
            'document_checklist' => ['acad.transcript' => ['status' => 'accepted', 'notes' => 'Keep'],
                'add.other_certs' => ['status' => 'under_review']],
        ]);
        $other = Lead::create(['first_name' => 'Other', 'last_name' => 'Contact', 'is_student' => true]);
        foreach (['one', 'two'] as $name) {
            $file = $lead->documents()->make(['original_name' => $name.'.pdf', 'file_path' => 'test/'.$name.'.pdf',
                'source_variant' => 'crm-upload', 'checklist_key' => 'acad.transcript']);
            $file->saveQuietly();
            Storage::disk('local')->put($file->file_path, 'sample');
            $ids[] = $file->id;
        }
        $path = '/portal/unified-crm/contacts/'.$lead->id.'/documents';
        $secondary = ['key' => 'add.other_certs', 'previous' => 'under_review', 'file' => $file->id];
        $this->postJson($path, ['kind' => 'link'] + $secondary)->assertOk();
        $primary = ['kind' => 'unlink', 'key' => 'acad.transcript', 'previous' => 'accepted', 'file' => $file->id];
        $this->postJson('/portal/unified-crm/contacts/'.$other->id.'/documents', ['previous' => null] + $primary)->assertNotFound();
        $this->postJson($path, ['previous' => null] + $primary)->assertConflict();
        $this->postJson($path, $primary)->assertOk()->assertJsonCount(2, 'files')
            ->assertJsonPath('files.0.checklistKeys', ['add.other_certs'])->assertJsonCount(1, 'activity.changes')
            ->assertJsonPath('activity.title', 'Document unlinked')->assertJsonPath('activity.actor', $admin->name)
            ->assertJsonPath('activity.fileId', $file->id);
        $this->assertSame('accepted', $lead->refresh()->document_checklist['acad.transcript']['status']);
        $this->postJson($path, $primary)->assertConflict();
        $this->postJson($path, ['file' => $ids[0]] + $primary)->assertOk()
            ->assertJsonPath('activity.changes.1.new', 'Pending');
        $this->assertSame(['notes' => 'Keep'], $lead->refresh()->document_checklist['acad.transcript']);
        $this->assertSame('under_review', $lead->document_checklist['add.other_certs']['status']);
        $this->postJson($path, ['kind' => 'unlink'] + $secondary)->assertOk()
            ->assertJsonPath('activity.changes.1.old', 'Under Review')->assertJsonCount(2, 'files')
            ->assertJsonPath('files.0.checklistKeys', []);
        Storage::disk('local')->assertExists($file->file_path);
        $history = app(\App\Services\UnifiedCrmLeadActivity::class)->history([$lead->id], true);
        $this->assertCount(3, collect($history[$lead->id])->where('title', 'Document unlinked'));
    }

    public function test_checklist_follows_services_without_copying_or_losing_files(): void
    {
        $this->app['env'] = 'local';
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]))
            ->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $lead = Lead::create(['first_name' => 'Example', 'last_name' => 'Contact',
            'custom_documents' => [['key' => 'custom.school', 'name' => 'Extra', 'section' => 'Offer and Academic Documents']],
            'document_checklist' => ['acad.transcript' => ['status' => 'accepted']],
        ]);
        $file = $lead->documents()->make(['original_name' => 'Transcript.pdf', 'file_path' => 'test/one.pdf',
            'checklist_key' => 'acad.transcript']);
        $file->saveQuietly();
        $path = '/portal/unified-crm/contacts/'.$lead->id;
        $load = function (array $services) use ($lead, $path, $file) {
            $lead->forceFill($services)->saveQuietly();
            $response = $this->getJson($path.'/files')->assertOk()
                ->assertJsonCount(1, 'files')->assertJsonPath('files.0.id', $file->id);
            $items = collect($response->json('sections'))->pluck('items')->flatten(1);
            $this->assertSame($items->count(), $items->unique('id')->count());
            $this->assertTrue($items->contains('id', 'pers.passport'));

            return $items->keyBy('id');
        };
        $this->assertCount(3, $load([]));
        $this->assertCount(3, $load(['is_accommodation_client' => true]));
        $english = $load(['is_english_student' => true]);
        $this->assertTrue($english->has(['acad.english_test', 'agree.engagement_english']));
        $this->assertFalse($english->has('custom.school'));
        $education = $load(['is_student' => true]);
        $this->assertTrue($education->has(['custom.school', 'agree.proposal', 'acad.transcript']));
        $this->assertSame(['Education', 'English'], $education['acad.english_test']['services']);
        $this->assertFalse($education->has('imm.inz1012'));
        $both = $load(['is_english_student' => false, 'is_immigration_case' => true]);
        $this->assertSame(['Education', 'Immigration'], $both['agree.consultancy']['services']);
        $this->assertFalse($both->has('agree.engagement_english'));
        $immigration = $load(['is_student' => false]);
        $this->assertTrue($immigration->has('imm.inz1012'));
        $this->assertFalse($immigration->has('acad.transcript'));
        $this->getJson($path.'/files')->assertOk()
            ->assertJsonPath('inactiveServices', ['acad.transcript' => ['Education']])
            ->assertJsonPath('inactiveReviews', ['acad.transcript' => 'accepted']);
        $this->postJson($path.'/documents', ['key' => 'acad.transcript', 'kind' => 'item',
            'previous' => 'accepted', 'status' => 'under_review'])->assertUnprocessable();
        $restored = $load(['is_student' => true, 'is_immigration_case' => false,
            'education_stage' => Lead::EDUCATION_STAGES_IMMIGRATION[0]]);
        $this->assertTrue($restored->has('imm.inz1012'));
        $this->assertSame('accepted', $restored['acad.transcript']['status']);
    }

    public function test_mock_files_list_contains_only_tagged_samples_on_the_requested_contact(): void
    {
        $this->app['env'] = 'local';
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]))
            ->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        Storage::fake('local');
        $lead = Lead::create(['first_name' => 'Sample', 'last_name' => 'Contact']);
        $other = Lead::create(['first_name' => 'Other', 'last_name' => 'Contact']);
        $mock = $lead->documents()->make([
            'original_name' => 'Sample study plan.pdf', 'file_path' => 'unified-crm-samples/sample.pdf',
            'mime' => 'application/pdf', 'status' => LeadDocument::STATUS_UNDER_REVIEW,
            'source_variant' => 'crm-preview:education',
        ]);
        $mock->saveQuietly();
        Storage::disk('local')->put($mock->file_path, '%PDF-1.4 fixture');
        $lead->documents()->make(['original_name' => 'Regular document.pdf', 'file_path' => 'regular.pdf'])->saveQuietly();
        $other->documents()->make([
            'original_name' => 'Other sample.pdf', 'file_path' => 'other.pdf', 'source_variant' => 'crm-preview:education',
        ])->saveQuietly();

        $path = '/portal/unified-crm/contacts/'.$lead->id.'/files';
        $response = $this->getJson($path)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(1, 'files')
            ->assertJsonPath('files.0.name', 'Sample study plan.pdf')
            ->assertJsonPath('files.0.status', 'Under review')
            ->assertJsonMissingPath('files.0.file_path');
        $this->get($response->json('files.0.previewUrl'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs(User::factory()->create(['role' => 'sales', 'is_active' => true]))->getJson($path)->assertForbidden();
    }

    public function test_upload_confirms_a_valid_batch_and_a_retry_does_not_duplicate_documents(): void
    {
        $this->app['env'] = 'local';
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]))
            ->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        Storage::fake('local');
        $lead = Lead::create(['first_name' => 'Upload', 'last_name' => 'Fixture']);
        $path = '/portal/unified-crm/contacts/'.$lead->id.'/files';
        $batch = (string) Str::uuid();
        $pdf = fn ($name) => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n% Fixture\n");

        $badPath = tempnam(sys_get_temp_dir(), 'crm-upload-');
        try {
            file_put_contents($badPath, 'plain text');
            $this->post($path, ['batch' => $batch, 'files' => [
                $pdf('Okay.pdf'), new UploadedFile($badPath, 'Bad.pdf', 'application/pdf', null, true),
            ]], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('files.1');
        } finally {
            unlink($badPath);
        }
        $this->assertSame(0, $lead->documents()->count());

        foreach (range(1, 2) as $attempt) {
            $this->post($path, ['batch' => $batch, 'files' => [
                $pdf('First.pdf'), $pdf('Second.pdf'),
            ]], ['Accept' => 'application/json'])->assertOk()->assertJsonCount(2, 'files')
                ->assertJsonPath('files.0.name', 'Second.pdf')->assertJsonPath('files.0.status', 'Submitted')
                ->assertJsonPath('activity.title', 'Files uploaded')->assertJsonPath('activity.text', '2 files added to Files and proposals.')
                ->assertJsonPath('files.0.uploadBatch', $batch)->assertJsonPath('activity.uploadBatch', $batch);
        }
        foreach ($lead->documents()->get() as $document) {
            Storage::disk('local')->assertExists($document->file_path);
            $this->assertSame('crm-upload', $document->source_variant);
        }
        $this->assertSame(2, $lead->documents()->count());
        $this->assertSame(1, ActivityLog::where('action', 'lead.crm_files_uploaded')->where('entity_id', $lead->id)->count());
        Http::preventStrayRequests();
        $this->getJson('/portal/unified-crm/data')->assertOk()
            ->assertJsonPath("leadActivity.{$lead->id}.0.uploadBatch", $batch)
            ->assertJsonMissingPath("leadActivity.{$lead->id}.0.file_path");
    }

    public function test_file_actions_only_manage_documents_belonging_to_the_contact(): void
    {
        $this->app['env'] = 'local';
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $this->actingAs($admin)->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        Storage::fake('local');
        $lead = Lead::create(['first_name' => 'Actions', 'last_name' => 'Fixture']);
        $other = Lead::create(['first_name' => 'Another', 'last_name' => 'Fixture']);
        $file = $lead->documents()->make([
            'file_path' => 'crm-fixture/old.pdf', 'original_name' => 'Old.pdf', 'mime' => 'application/pdf',
            'status' => LeadDocument::STATUS_SUBMITTED, 'source_variant' => 'crm-upload',
        ]);
        $file->saveQuietly();
        Storage::disk('local')->put($file->file_path, '%PDF-1.4 fixture');
        $path = '/portal/unified-crm/contacts/'.$lead->id.'/files/'.$file->id;

        $this->postJson('/portal/unified-crm/contacts/'.$other->id.'/files/'.$file->id, ['action' => 'delete'])->assertNotFound();
        $this->postJson($path, ['action' => 'rename', 'name' => '../Wrong.pdf'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson($path, ['action' => 'rename', 'name' => 'Renamed document.pdf'])
            ->assertOk()->assertJsonPath('files.0.name', 'Renamed document.pdf')
            ->assertJsonPath('activity.title', 'File renamed')
            ->assertJsonPath('activity.fileId', $file->id)
            ->assertJsonPath('activity.filename', 'Renamed document.pdf')
            ->assertJsonPath('activity.actor', $admin->name)
            ->assertJsonPath('activity.changes.0', ['label' => 'File name', 'old' => 'Old.pdf', 'new' => 'Renamed document.pdf']);
        $this->postJson($path, ['action' => 'rename', 'name' => 'Renamed document.pdf'])
            ->assertOk()->assertJsonPath('activity', null);
        $this->assertSame('crm-fixture/old.pdf', $file->fresh()->file_path);
        $this->postJson($path, ['action' => 'status', 'status' => LeadDocument::STATUS_STAFF_SHARED])->assertUnprocessable();
        $this->postJson($path, ['action' => 'status', 'status' => LeadDocument::STATUS_UNDER_REVIEW])
            ->assertOk()->assertJsonPath('files.0.status', 'Under review')
            ->assertJsonPath('activity.title', 'File status changed')
            ->assertJsonPath('activity.fileId', $file->id)
            ->assertJsonPath('activity.filename', 'Renamed document.pdf')
            ->assertJsonPath('activity.actor', $admin->name)
            ->assertJsonPath('activity.changes.0', ['label' => 'Status', 'old' => 'Submitted', 'new' => 'Under review']);
        $this->postJson($path, ['action' => 'status', 'status' => LeadDocument::STATUS_UNDER_REVIEW])
            ->assertOk()->assertJsonPath('activity', null);
        $this->assertSame($admin->id, $file->fresh()->reviewed_by);
        $this->postJson($path, ['action' => 'delete'])->assertOk()->assertJsonCount(0, 'files')
            ->assertJsonPath('activity.title', 'File deleted')
            ->assertJsonPath('activity.filename', 'Renamed document.pdf')
            ->assertJsonPath('activity.actor', $admin->name)
            ->assertJsonCount(0, 'activity.changes');
        $this->postJson($path, ['action' => 'delete'])->assertNotFound();
        $this->assertNull($file->fresh());
        Storage::disk('local')->assertMissing('crm-fixture/old.pdf');

        Http::preventStrayRequests();
        $history = "leadActivity.{$lead->id}";
        $this->getJson('/portal/unified-crm/data')->assertOk()
            ->assertJsonCount(3, $history)
            ->assertJsonPath($history.'.0.title', 'File deleted')
            ->assertJsonPath($history.'.0.filename', 'Renamed document.pdf')
            ->assertJsonPath($history.'.0.actor', $admin->name)
            ->assertJsonPath($history.'.1.fileId', $file->id)
            ->assertJsonPath($history.'.1.changes.0.new', 'Under review')
            ->assertJsonPath($history.'.2.changes.0.old', 'Old.pdf')
            ->assertJsonMissingPath("leadActivity.{$other->id}");
    }

    public function test_contact_profile_endpoints_reject_unauthorized_users_and_non_local_requests(): void
    {
        $this->app['env'] = 'local';
        $this->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $lead = new Lead(['first_name' => 'Sample', 'last_name' => 'Contact']);
        $lead->saveQuietly();
        $contact = '/portal/unified-crm/contacts/'.$lead->id;
        $sales = User::factory()->create(['role' => 'sales', 'is_active' => true]);

        $this->actingAs($sales)->getJson($contact.'/personal-information')->assertForbidden();
        $this->actingAs($sales)->postJson($contact.'/personal-information', [])->assertForbidden();
        $this->actingAs($sales)->getJson($contact.'/assessment?edit=1')->assertForbidden();
        $this->actingAs($sales)->postJson($contact.'/assessment', [])->assertForbidden();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => false]);
        $this->actingAs($admin)->getJson($contact.'/assessment?edit=1')->assertForbidden();

        $admin->forceFill(['is_active' => true])->saveQuietly();
        $this->app['env'] = 'production';
        config(['services.unified_crm.enabled' => false]);
        $this->actingAs($admin)->getJson($contact.'/assessment?edit=1')->assertNotFound();
    }
}
