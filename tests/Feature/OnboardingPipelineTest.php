<?php

namespace Tests\Feature;

use App\Listeners\MarkMessageLogSent;
use App\Mail\TemplatedMessage;
use App\Models\AccommodationAgreement;
use App\Models\AccommodationHomeEnquiry;
use App\Models\AccommodationViewingSlot;
use App\Models\EoiSubmission;
use App\Models\MessageLog;
use App\Models\MessageTemplate;
use App\Models\PreTenancyForm;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as AssertInertia;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class OnboardingPipelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_pagination_keeps_home_enquiries_and_ordinary_registrations_separate(): void
    {
        $this->withoutVite();
        $registration = $this->submission(['status' => 'new', 'form_type' => 'hot']);
        for ($i = 1; $i <= 15; $i++) {
            AccommodationHomeEnquiry::create([
                'submission_token' => (string) Str::uuid(), 'full_name' => 'Cold Applicant '.$i,
                'email' => "cold{$i}@example.test", 'phone' => '0211234567', 'suburbs' => ['Albany'],
                'home_size' => 'Two bedrooms', 'household_size' => 2, 'furnishing' => 'Either is fine',
                'weekly_budget' => 600, 'move_in_date' => '2027-01-01',
                'stay_duration' => 'Long-term (12 months or more)', 'requirements' => 'None',
                'source' => AccommodationHomeEnquiry::SOURCE,
            ]);
        }
        $url = '/portal/accommodation/onboarding?stage=registration';
        $this->actingAs($this->user())->get($url)->assertInertia(fn (AssertInertia $page) => $page
            ->where('stageCounts.registration', 16)->where('submissions.total', 16)->has('submissions.data', 15));
        $this->get($url.'&page=2')->assertInertia(fn (AssertInertia $page) => $page
            ->has('submissions.data', 1)->where('submissions.data.0.id', $registration->id)
            ->missing('submissions.data.0.record_type'));
        $this->get($url.'&form_type=hot')->assertInertia(fn (AssertInertia $page) => $page
            ->where('stageCounts.registration', 1)->where('submissions.total', 1));
        $this->get($url.'&lead_type=hot')->assertInertia(fn (AssertInertia $page) => $page
            ->where('stageCounts.registration', 1)->where('submissions.total', 1)
            ->where('submissions.data.0.lead_type', 'hot'));
        $this->get($url.'&lead_type=cold')->assertInertia(fn (AssertInertia $page) => $page
            ->where('stageCounts.registration', 15)->where('submissions.total', 15)
            ->where('submissions.data.0.lead_type', 'cold')->where('submissions.data.0.property_label', null));
    }

    public function test_listing_registration_review_and_assignment_keep_the_full_applicant_history(): void
    {
        $property = $this->property();
        $this->withoutVite()->get('/accommodation/expression-of-interest-hot?listing='.$property->id)
            ->assertInertia(fn (AssertInertia $page) => $page->where('listingId', $property->id));
        $this->post('/accommodation/expression-of-interest-hot', $this->fullPublic([
            'property_id' => $property->id, 'property_interested' => 'Stale listing label',
        ]))->assertSessionHasNoErrors();
        $source = EoiSubmission::sole();
        $this->assertSame($property->id, $source->property_id);
        $this->assertSame($property->address, $source->property_interested);
        $alaine = User::factory()->create(['role' => 'accommodation', 'name' => 'Alaine', 'email' => config('accommodation_onboarding.owners.Alaine')]);
        $janille = User::factory()->create(['role' => 'accommodation', 'name' => 'Janille', 'email' => config('accommodation_onboarding.owners.Janille')]);
        $other = $this->user();
        $path = "/portal/accommodation/applications/{$source->id}";

        $this->actingAs($alaine)->patch($path.'/registration-review', ['decision' => 'reviewed'])->assertSessionHasNoErrors();
        $this->patch($path.'/registration-review', ['decision' => 'not_approved'])->assertSessionHasNoErrors();
        $this->post($path.'/assign', ['user_id' => $other->id])->assertSessionHasErrors('user_id');
        $this->post($path.'/assign', ['user_id' => $alaine->id])->assertSessionHasNoErrors();
        $this->post($path.'/assign', ['user_id' => $janille->id])->assertSessionHasNoErrors();
        $this->actingAs($janille)->get('/portal/accommodation/onboarding?stage=registration&assigned_to=me&search=0211234567')
            ->assertInertia(fn (AssertInertia $page) => $page->has('options.stages', 10)
                ->where('options.stages.0.label', 'Registration / Leads')->where('options.stages.9.label', 'Welcome Email Sent')
                ->where('options.team.0.name', 'Alaine')->where('options.team.1.name', 'Janille')
                ->has('submissions.data', 1)->where('submissions.data.0.stage_label', 'Registration / Leads'));
        $this->get($path)->assertInertia(fn (AssertInertia $page) => $page
            ->where('submission.status', 'declined')
            ->where('history.0.assignment.old', 'Alaine')->where('history.0.assignment.new', 'Janille')
            ->etc());
        $this->patch($path.'/registration-review', ['decision' => 'approved'])->assertSessionHasNoErrors();
        $this->assertSame('shortlisted', $source->fresh()->status);
        $this->assertNotNull($source->fresh()->registration_reviewed_at);
    }

    public function test_duplicate_review_requires_approval_and_preserves_applications_and_tenancies(): void
    {
        $this->withoutVite();
        $property = $this->property();
        $tenant = Tenant::create([
            'property_id' => $property->id, 'first_name' => 'Jane', 'family_name' => 'Doe',
            'email' => 'jane@example.test', 'phone' => '+64 21 123 4567',
            'contract_end' => '2026-12-31', 'contract_start' => '2026-01-01', 'current_status' => 'active',
        ]);
        $first = $this->submission(['email' => 'jane@example.test', 'full_legal_name' => 'Jane Doe']);
        $other = $this->submission(['email' => 'other@example.test', 'full_legal_name' => 'Other Person']);
        $reviewer = $this->user();
        $url = '/portal/accommodation/duplicate-review';
        $pair = ['first' => 'application-'.$first->id, 'second' => 'tenant-'.$tenant->id, 'decision' => 'merged'];

        $this->actingAs(User::factory()->create(['role' => 'education']))->post($url, $pair + ['confirm' => true])->assertForbidden();
        $this->actingAs($reviewer)->get($url)->assertInertia(fn (AssertInertia $page) => $page
            ->has('candidates.data', 3)->has('groups', 0));
        $this->assertDatabaseCount('accommodation_duplicate_reviews', 0);
        $this->postJson($url, $pair)->assertUnprocessable()->assertJsonValidationErrors('confirm');
        $this->post($url, $pair + ['confirm' => true])->assertRedirect($url);
        $this->assertDatabaseHas('accommodation_duplicate_reviews', [
            'first_record' => $pair['first'], 'second_record' => $pair['second'], 'decision' => 'merged', 'reviewed_by' => $reviewer->id,
        ]);
        $this->post($url, [
            'first' => 'application-'.$other->id, 'second' => 'tenant-'.$tenant->id, 'decision' => 'dismissed',
        ])->assertRedirect($url);
        $this->get($url)->assertInertia(fn (AssertInertia $page) => $page
            ->has('groups', 1)->has('groups.0', 2)->has('candidates.data', 1));
        $this->assertDatabaseCount('accommodation_eoi_submissions', 2);
        $this->assertDatabaseCount('accommodation_tenants', 1);
        $this->assertNull($first->fresh()->converted_to_tenant_id);
        $this->assertNull($other->fresh()->converted_to_tenant_id);
        $this->assertSame('2026-12-31', $tenant->fresh()->contract_end->toDateString());
    }

    public function test_applicant_viewing_moves_only_after_invitation_and_matching_booked_slot(): void
    {
        $this->withoutVite();
        Mail::fake();
        $this->travelTo(now('Pacific/Auckland')->setDate(2026, 11, 27)->setTime(10, 0));
        $property = $this->property();
        $source = $this->submission(['status' => 'shortlisted', 'property_id' => $property->id]);
        $slot = AccommodationViewingSlot::create([
            'property_id' => $property->id, 'property_address' => $property->address,
            'viewing_date' => '2026-11-30', 'start_time' => '11:00', 'capacity' => 2,
        ]);
        $base = '/portal/accommodation/compose';
        $this->actingAs($this->user())->get($base.'?onboarding='.$source->id)
            ->assertInertia(fn (AssertInertia $page) => $page->where('onboardingDraft.action_id', $property->id));
        $this->post($base.'/exalt-template/send', $this->mailPayload($source, '02', $property->id))
            ->assertSessionHasNoErrors();
        $this->assertSame('shortlisted', $source->fresh()->status);
        $this->deliverMail();
        $this->assertSame('viewing_email_sent', $source->fresh()->status);
        $mail = Mail::queued(TemplatedMessage::class)->first();
        preg_match('/href="([^"]+)"/', $mail->markdownBody, $matches);
        $link = html_entity_decode($matches[1]);
        $booking = ['slot_id' => $slot->id, 'name' => $source->full_legal_name, 'email' => $source->email, 'mobile' => $source->mobile];
        $this->postJson($link, [...$booking, 'email' => 'other@example.test'])->assertUnprocessable();
        $this->post($link, $booking)->assertSessionHasNoErrors();
        $this->post($link, $booking)->assertSessionHasNoErrors();
        $source->refresh();
        $this->assertSame('viewing_booked', $source->status);
        $this->assertSame($slot->attendees()->sole()->id, $source->viewing_attendee_id);
        $this->getJson('/portal/accommodation/calendar/events?start=2026-11-30&end=2026-11-30')
            ->assertJsonCount(1)->assertJsonPath('0.source_type', 'group_viewing');
        $this->patchJson("/portal/accommodation/applications/{$source->id}/status", ['status' => 'viewing_completed'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->travelTo(now('Pacific/Auckland')->setDate(2026, 11, 30)->setTime(12, 0));
        $this->patch("/portal/accommodation/applications/{$source->id}/status", ['status' => 'viewing_completed'])->assertSessionHasNoErrors();
        $this->post($base.'/exalt-template/send', $this->mailPayload($source, '04', $source->id))->assertSessionHasNoErrors();
        $this->deliverMail();
        $this->assertSame('pre_tenancy_form_sent', $source->fresh()->status);
    }

    public function test_full_invoice_payment_then_delivered_welcome_are_required_for_final_stage(): void
    {
        $this->withoutVite();
        Mail::fake();
        Storage::fake('local');
        $property = $this->property();
        $tenant = Tenant::create([
            'property_id' => $property->id, 'first_name' => 'Jane', 'family_name' => 'Doe',
            'contract_type' => 'fixed_term', 'current_status' => 'active', 'email' => 'jane@example.com',
        ]);
        $source = $this->submission([
            'status' => 'invoice_sent', 'converted_to_tenant_id' => $tenant->id, 'property_id' => $property->id,
            'invoice_amount_nzd' => 1095,
        ]);
        $this->patchStatus($source, ['status' => 'payment_confirmed', 'verified_move_in_amount_nzd' => 1094.99])->assertSessionHasErrors('verified_move_in_amount_nzd');
        $this->assertSame('invoice_sent', $source->fresh()->status);
        $this->patchStatus($source, ['status' => 'payment_confirmed', 'verified_move_in_amount_nzd' => 1095])->assertSessionHasNoErrors();
        $this->assertSame('1095.00', $source->fresh()->verified_move_in_amount_nzd);
        $this->post('/portal/accommodation/compose/exalt-template/send', [
            ...$this->mailPayload($source, '08', $tenant->id),
            'attachments' => [UploadedFile::fake()->create('condition-report.pdf', 1, 'application/pdf')],
        ])->assertSessionHasNoErrors();
        $this->get('/portal/accommodation/onboarding?stage=welcome_sent')->assertInertia(fn (AssertInertia $page) => $page->has('submissions.data', 0));
        $this->deliverMail();
        $this->assertNotNull($source->fresh()->welcome_email_sent_at);
        $this->get('/portal/accommodation/onboarding?stage=welcome_sent')
            ->assertInertia(fn (AssertInertia $page) => $page->has('submissions.data', 1)
                ->where('submissions.data.0.stage_label', 'Welcome Email Sent'));
    }

    public function test_issued_invoice_delivery_advances_the_matching_signed_application(): void
    {
        if (! Schema::hasTable('accommodation_rental_invoices')) {
            $this->markTestSkipped('Run alongside the issued rental-invoice migration.');
        }
        Mail::fake();
        Storage::fake('local');
        $property = $this->property();
        $tenant = Tenant::create([
            'property_id' => $property->id, 'first_name' => 'Jane', 'family_name' => 'Doe',
            'contract_type' => 'fixed_term', 'current_status' => 'pending_payment', 'email' => 'jane@example.com',
        ]);
        $source = $this->submission(['status' => 'agreement_signed', 'converted_to_tenant_id' => $tenant->id, 'property_id' => $property->id]);
        $agreement = AccommodationAgreement::create([
            'status' => 'signed', 'agreement_type' => 'standard_flatmate', 'eoi_submission_id' => $source->id, 'data' => [],
        ]);
        $invoice = DB::table('accommodation_rental_invoices')->insertGetId([
            'tenant_id' => $tenant->id, 'kind' => 'move-in', 'reference' => 'EXALT-MI-TEST', 'pdf_path' => 'test-invoice.pdf',
            'submission_key' => (string) \Illuminate\Support\Str::uuid(), 'submission_hash' => str_repeat('a', 64),
            'details' => json_encode(['agreement_id' => $agreement->id, 'property' => $property->address, 'due_date' => '2026-12-02', 'total_cents' => 109500]),
        ]);
        Storage::disk('local')->put('test-invoice.pdf', '%PDF-sample');
        $this->actingAs($this->user())->post('/portal/accommodation/compose/exalt-template/send', $this->mailPayload($source, '07', $invoice))
            ->assertSessionHasNoErrors();
        $this->assertSame('agreement_signed', $source->fresh()->status);
        $this->deliverMail();
        $this->assertSame('invoice_sent', $source->fresh()->status);
        $this->assertSame('1095.00', $source->fresh()->invoice_amount_nzd);
        $this->assertEquals($invoice, $source->fresh()->move_in_invoice_id);
    }

    private function mailPayload(EoiSubmission $source, string $templateNumber, int $recordId): array
    {
        $template = MessageTemplate::where('key', 'exalt_client_'.$templateNumber)->sole();
        $metadata = app(\App\Services\Accommodation\ExaltEmailTemplates::class)->metadata($template);

        return ['template_id' => $template->id, 'action_id' => $recordId, 'email' => $source->email,
            'onboarding_id' => $source->id, 'fields' => array_fill_keys(array_column($metadata['fields'], 'key'), 'Sample')];
    }

    private function deliverMail(): void
    {
        $log = MessageLog::latest('id')->firstOrFail();
        $email = (new Email)->from('sender@example.test')->to($log->recipient_address)->text('Synthetic test');
        $email->getHeaders()->addTextHeader('X-Log-Id', (string) $log->id);
        $sent = new \Symfony\Component\Mailer\SentMessage($email, new Envelope(new Address('sender@example.test'), [new Address($log->recipient_address)]));
        (new MarkMessageLogSent)->handle(new MessageSent(new \Illuminate\Mail\SentMessage($sent)));
    }

    private function user(): User
    {
        return User::factory()->create(['role' => 'accommodation']);
    }

    private function property(array $o = []): Property
    {
        return Property::create(array_merge([
            'name' => 'Test House', 'rent_single' => 200, 'status' => 'available',
            'is_active' => true, 'total_rooms' => 4, 'code' => '1', 'address' => '1 Test St',
        ], $o));
    }

    /** Full set of NOT-NULL EOI fields + overrides. */
    private function eoi(array $o = []): array
    {
        return array_merge([
            'full_legal_name' => 'Jane Q Doe', 'id_number' => 'LX1', 'visa_status' => 'Work Visa',
            'nationality' => 'Filipino', 'preferred_name' => 'Jane', 'email' => 'jane@example.com',
            'mobile' => '0211234567', 'age' => 28,
            'room_type_interest' => 'One Ensuite Room (private toilet and bathroom)',
            'tenancy_start_date' => '2026-07-01', 'stay_duration' => '12 months',
            'occupants' => 'Just me', 'occupant_ages' => '28', 'employment_status' => 'Full-time employment',
            'current_address' => '1 Test St', 'current_address_duration' => '2 years',
            'living_situation' => 'Renting', 'reason_for_moving' => 'Closer to work',
            'drinks_alcohol' => 'Socially', 'work_hours' => 'Day', 'flatmate_description' => 'Tidy',
            'preferred_viewing_time' => 'Flexible',
        ], $o);
    }

    private function submission(array $o = []): EoiSubmission
    {
        return EoiSubmission::create($this->eoi(array_merge(['form_type' => 'cold'], $o)));
    }

    private function patchStatus(EoiSubmission $s, array $payload)
    {
        return $this->actingAs($this->user())
            ->from("/portal/accommodation/applications/{$s->id}")
            ->patch("/portal/accommodation/applications/{$s->id}/status", $payload);
    }

    // ---- Public submission still works -----------------------------------

    public function test_public_cold_submission_still_works(): void // 1
    {
        $this->post('/accommodation/expression-of-interest-cold', $this->fullPublic())
            ->assertRedirect('/accommodation/expression-of-interest-cold');
        $this->assertDatabaseHas('accommodation_eoi_submissions', ['email' => 'jane@example.com', 'form_type' => 'cold', 'status' => 'new']);
    }

    public function test_public_hot_submission_still_works(): void // 2
    {
        $this->post('/accommodation/expression-of-interest-hot', $this->fullPublic(['property_interested' => 'Glenfield Room']))
            ->assertRedirect('/accommodation/expression-of-interest-hot');
        $this->assertDatabaseHas('accommodation_eoi_submissions', ['form_type' => 'hot', 'property_interested' => 'Glenfield Room']);
    }

    public function test_hot_submission_stores_property_interested(): void // 3
    {
        $this->post('/accommodation/expression-of-interest-hot', $this->fullPublic(['property_interested' => 'Vazey Way']));
        $this->assertDatabaseHas('accommodation_eoi_submissions', ['form_type' => 'hot', 'property_interested' => 'Vazey Way', 'lead_temperature' => 'hot']);
    }

    public function test_staff_list_returns_submissions(): void // 4
    {
        $this->submission(['status' => 'reviewed']);
        $this->actingAs($this->user())->get('/portal/accommodation/onboarding')
            ->assertInertia(fn (AssertInertia $p) => $p->component('portal/accommodation/Applications')->has('submissions.data', 1));
    }

    // ---- State machine ----------------------------------------------------

    public function test_booking_and_sent_milestones_cannot_be_claimed_by_manual_status_updates(): void
    {
        foreach ([
            'viewing_email_sent' => 'shortlisted',
            'viewing_booked' => 'viewing_email_sent',
            'post_viewing_followup' => 'viewing_completed',
            'pre_tenancy_form_sent' => 'post_viewing_followup',
            'agreement_sent' => 'pre_tenancy_form_completed',
        ] as $target => $initial) {
            $source = $this->submission(['status' => $initial]);
            $this->patchStatus($source, ['status' => $target, 'viewing_scheduled_at' => '2026-12-01 11:00:00'])
                ->assertSessionHasErrors('status');
            $this->assertSame($initial, $source->fresh()->status);
        }
    }

    public function test_valid_transition_succeeds(): void // 5
    {
        $s = $this->submission(); // new
        $this->patchStatus($s, ['status' => 'reviewed'])->assertRedirect();
        $this->assertEquals('reviewed', $s->fresh()->status);
    }

    public function test_invalid_transition_fails(): void // 6
    {
        $s = $this->submission(); // new -> agreement_sent is not allowed
        $this->patchStatus($s, ['status' => 'agreement_sent'])->assertSessionHasErrors(['status']);
        $this->assertEquals('new', $s->fresh()->status);
    }

    public function test_shortlisted_cannot_claim_a_viewing_email_without_sending_it(): void
    {
        $s = $this->submission(['status' => 'shortlisted']);
        $this->patchStatus($s, ['status' => 'viewing_email_sent'])->assertSessionHasErrors('status');

        $fresh = $s->fresh();
        $this->assertEquals('shortlisted', $fresh->status);
        $this->assertNull($fresh->viewing_email_sent_at);
    }

    public function test_viewing_booked_requires_scheduled_at(): void // 7
    {
        $s = $this->submission(['status' => 'viewing_email_sent']);
        $this->patchStatus($s, ['status' => 'viewing_booked'])->assertSessionHasErrors(['viewing_scheduled_at']);

        $this->patchStatus($s, ['status' => 'viewing_booked', 'viewing_scheduled_at' => '2026-07-01 10:00:00'])->assertSessionHasErrors('status');
        $this->assertEquals('viewing_email_sent', $s->fresh()->status);
        $this->assertNull($s->fresh()->viewing_scheduled_at);
    }

    public function test_viewing_completed_cannot_claim_a_proposal_email_without_sending_it(): void
    {
        $s = $this->submission(['status' => 'viewing_completed']);
        $this->patchStatus($s, ['status' => 'post_viewing_followup'])->assertSessionHasErrors('status');

        $fresh = $s->fresh();
        $this->assertEquals('viewing_completed', $fresh->status);
        $this->assertNull($fresh->post_viewing_followup_at);
    }

    public function test_invoice_stage_cannot_be_manually_marked_sent(): void
    {
        $s = $this->submission(['status' => 'agreement_signed']);
        $this->patchStatus($s, ['status' => 'invoice_sent', 'invoice_amount_nzd' => 100])->assertSessionHasErrors(['status']);
        $this->assertSame('agreement_signed', $s->fresh()->status);
    }

    // ---- Convert to tenant ------------------------------------------------

    public function test_convert_creates_links_and_moves_in(): void // 9, 10, 11, 12
    {
        $property = $this->property();
        $s = $this->submission(['status' => 'payment_confirmed', 'property_id' => $property->id]);

        $this->actingAs($this->user())
            ->post("/portal/accommodation/applications/{$s->id}/convert", [
                'property_id' => $property->id, 'first_name' => 'Jane', 'family_name' => 'Doe',
                'contract_type' => 'fixed_term', 'contract_start' => '2026-07-01', 'weekly_rent_nzd' => 250,
            ])->assertRedirect();

        $tenant = Tenant::where('first_name', 'Jane')->first();
        $this->assertNotNull($tenant);                                      // 10 created
        $this->assertEquals($property->id, $tenant->property_id);
        $this->assertEquals($s->id, $tenant->converted_from_viewer_id);    // bridge activated
        $this->assertEquals($tenant->id, $s->fresh()->converted_to_tenant_id); // 11 linked
        $this->assertEquals('moved_in', $s->fresh()->status);              // 12 moved_in
    }

    public function test_convert_blocked_before_payment(): void
    {
        $property = $this->property();
        $s = $this->submission(['status' => 'reviewed', 'property_id' => $property->id]);
        $this->actingAs($this->user())
            ->from("/portal/accommodation/applications/{$s->id}")
            ->post("/portal/accommodation/applications/{$s->id}/convert", [
                'property_id' => $property->id, 'first_name' => 'Jane', 'family_name' => 'Doe',
                'contract_type' => 'fixed_term', 'contract_start' => '2026-07-01',
            ]);
        $this->assertNull($s->fresh()->converted_to_tenant_id);
    }

    // ---- Custom actions ---------------------------------------------------

    public function test_assign_to_user(): void // 13
    {
        $s = $this->submission();
        $assignee = User::factory()->create(['role' => 'accommodation', 'email' => config('accommodation_onboarding.owners.Janille')]);
        $this->actingAs($this->user())
            ->post("/portal/accommodation/applications/{$s->id}/assign", ['user_id' => $assignee->id])
            ->assertRedirect();
        $this->assertEquals($assignee->id, $s->fresh()->assigned_to_user_id);
    }

    public function test_link_to_property_backfills_string(): void // 14
    {
        $property = $this->property(['address' => '99 Linked Rd']);
        $s = $this->submission(['property_interested' => null]);
        $this->actingAs($this->user())
            ->post("/portal/accommodation/applications/{$s->id}/link-property", ['property_id' => $property->id])
            ->assertRedirect();
        $fresh = $s->fresh();
        $this->assertEquals($property->id, $fresh->property_id);
        $this->assertEquals('99 Linked Rd', $fresh->property_interested);
    }

    public function test_add_internal_note_appends(): void // 15
    {
        $s = $this->submission();
        $this->actingAs($this->user())->post("/portal/accommodation/applications/{$s->id}/note", ['note' => 'Called applicant']);
        $this->assertStringContainsString('Called applicant', $s->fresh()->internal_notes);
        $this->assertStringContainsString(now()->toDateString(), $s->fresh()->internal_notes);
    }

    // ---- Soft delete ------------------------------------------------------

    public function test_soft_delete_only_terminal(): void // 16, 17
    {
        $active = $this->submission(['status' => 'reviewed']);
        $this->actingAs($this->user())->delete("/portal/accommodation/applications/{$active->id}");
        $this->assertNull($active->fresh()->deleted_at);             // 17 active not deleted

        $declined = $this->submission(['status' => 'declined']);
        $this->actingAs($this->user())->delete("/portal/accommodation/applications/{$declined->id}");
        $this->assertSoftDeleted($declined);                          // 16 terminal deleted
    }

    public function test_archive_restore_and_test_deletion_refresh_counts_without_changing_stage_history(): void
    {
        $this->withoutVite();
        $staff = $this->user();
        $kept = $this->submission(['status' => 'shortlisted', 'form_type' => 'hot', 'full_legal_name' => 'Matching tenant', 'assigned_to_user_id' => $staff->id]);
        $archived = $this->submission(['status' => 'shortlisted', 'assigned_to_user_id' => $staff->id, 'internal_notes' => 'Retain this history']);
        $test = $this->submission(['status' => 'viewing_email_sent', 'form_type' => 'hot']);
        $welcomed = $this->submission(['status' => 'moved_in', 'form_type' => 'cold', 'welcome_email_sent_at' => now()]);
        $registration = $this->submission(['status' => 'declined', 'form_type' => 'cold']);
        $list = '/portal/accommodation/onboarding';
        $path = fn ($submission) => '/portal/accommodation/applications/'.$submission->id;
        $updatedAt = $archived->fresh()->updated_at;

        $this->actingAs($staff)->from($path($archived))->patch($path($archived).'/archive')->assertRedirect($path($archived));
        $this->assertNotNull($archived->fresh()->archived_at);
        $this->assertEquals($updatedAt, $archived->fresh()->updated_at);
        $this->delete($path($test), ['test_record' => true])->assertRedirect($list);
        $this->assertSoftDeleted($test);
        $this->get($list.'?stage=shortlisted')->assertInertia(fn (AssertInertia $page) => $page
            ->where('stageCounts.all', 3)->where('stageCounts.shortlisted', 1)->where('stageCounts.viewing_approved', 0)
            ->where('stageCounts.welcome_sent', 1)->where('stageCounts.payment_confirmed', 0)->where('stageCounts.registration', 1)
            ->has('submissions.data', 1)->where('submissions.data.0.id', $kept->id));
        $this->get($list.'?assigned_to=me&search=Matching')->assertInertia(fn (AssertInertia $page) => $page
            ->where('stageCounts.all', 1)->where('stageCounts.shortlisted', 1)->where('stageCounts.welcome_sent', 0));
        $this->get($list.'?view=archived')->assertInertia(fn (AssertInertia $page) => $page
            ->has('submissions.data', 1)->where('submissions.data.0.id', $archived->id)->where('stageCounts', []));
        $this->get($path($archived))->assertInertia(fn (AssertInertia $page) => $page->where('submission.status', 'shortlisted')
            ->where('submission.internal_notes', 'Retain this history'));
        $dashboard = $this->get('/portal/accommodation/dashboard')->assertOk()->inertiaProps();
        $this->assertSame(['total' => 3, 'new' => 0, 'hot' => 1, 'cold' => 2], $dashboard['applicationStats']);
        $this->assertEqualsCanonicalizing([$kept->id, $welcomed->id, $registration->id], array_column($dashboard['recentApplications'], 'id'));
        $this->patch($path($archived).'/restore')->assertSessionHas('success');
        $this->assertNull($archived->fresh()->archived_at);
        $this->get($list)->assertInertia(fn (AssertInertia $page) => $page->where('stageCounts.all', 4)->where('stageCounts.shortlisted', 2));
    }

    public function test_linked_agreements_can_be_archived_but_cannot_be_deleted_from_onboarding(): void
    {
        $source = $this->submission(['status' => 'agreement_signed']);
        $agreement = AccommodationAgreement::create([
            'eoi_submission_id' => $source->id, 'agreement_type' => 'standard_flatmate', 'status' => 'signed',
            'signing_token' => \Illuminate\Support\Str::random(48), 'data' => [],
        ]);
        $path = '/portal/accommodation/applications/'.$source->id;
        $this->actingAs($this->user())->from($path)->delete($path, ['test_record' => true])->assertSessionHas('error');
        $this->assertNotNull($source->fresh());
        $this->patch($path.'/archive')->assertSessionHas('success');
        $this->assertSame($source->id, $agreement->fresh()->eoiSubmission->id);
        $this->assertNotNull($source->fresh()->archived_at);
        $this->actingAs(User::factory()->create(['role' => 'education', 'portal_access' => ['accommodation']]))
            ->patch($path.'/restore')->assertForbidden();
    }

    // ---- Data / filters ---------------------------------------------------

    public function test_lead_temperature_denormalized(): void // 18
    {
        $hot = EoiSubmission::create($this->eoi(['form_type' => 'hot', 'property_interested' => 'X']));
        $this->assertEquals('hot', $hot->lead_temperature);
    }

    public function test_active_pipeline_excludes_terminals(): void // 19
    {
        $this->submission(['status' => 'reviewed']);
        $this->submission(['status' => 'moved_in']);
        $this->submission(['status' => 'declined']);

        $this->actingAs($this->user())->get('/portal/accommodation/onboarding?active_pipeline=1')
            ->assertInertia(fn (AssertInertia $p) => $p->has('submissions.data', 1)); // only the active one
    }

    public function test_stalling_filter(): void // 20
    {
        $stale = $this->submission(['status' => 'reviewed']);
        DB::table('accommodation_eoi_submissions')->where('id', $stale->id)->update(['updated_at' => now()->subDays(10)]);
        $this->submission(['status' => 'reviewed']); // fresh

        $this->actingAs($this->user())->get('/portal/accommodation/onboarding?days_at_stage_min=7')
            ->assertInertia(fn (AssertInertia $p) => $p->has('submissions.data', 1));
    }

    public function test_hot_cold_filter(): void // 21
    {
        EoiSubmission::create($this->eoi(['form_type' => 'hot', 'property_interested' => 'X', 'status' => 'reviewed']));
        EoiSubmission::create($this->eoi(['form_type' => 'cold', 'status' => 'reviewed']));

        $this->actingAs($this->user())->get('/portal/accommodation/onboarding?lead_temperature=hot')
            ->assertInertia(fn (AssertInertia $p) => $p->has('submissions.data', 1));
    }

    public function test_days_at_stage_calculates(): void // 22
    {
        $s = $this->submission();
        DB::table('accommodation_eoi_submissions')->where('id', $s->id)->update(['updated_at' => now()->subDays(5)]);
        $this->assertEquals(5, $s->fresh()->days_at_current_stage);
    }

    public function test_pre_tenancy_citizens_can_submit_both_form_types_with_only_valid_id(): void
    {
        $this->withoutVite();
        Storage::fake('local');
        Notification::fake();
        $submission = $this->submission(['status' => 'pre_tenancy_form_sent']);
        $general = '/apply/pre-tenancy';
        $onboarding = '/pre-tenancy/'.$submission->ensurePublicToken();
        $citizen = 'New Zealand citizen';
        $payload = $this->preTenancyPayload($citizen);

        foreach ([$general, $onboarding] as $url) {
            $this->get($url)->assertOk()->assertInertia(fn (AssertInertia $page) => $page
                ->component('accommodation/PreTenancyForm')->where('citizenshipOption', $citizen));
            $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('valid_id')
                ->assertJsonMissingValidationErrors('visa');
        }

        $this->from($general)->post($general, [
            ...$payload, 'valid_id' => UploadedFile::fake()->create('id.pdf', 5, 'application/pdf'),
        ])->assertRedirect($general)->assertSessionHas('success')->assertSessionHasNoErrors();
        $this->from($onboarding)->post($onboarding, [
            ...$payload, 'valid_id' => UploadedFile::fake()->create('id.pdf', 5, 'application/pdf'),
            'visa' => UploadedFile::fake()->create('previously-selected.pdf', 5, 'application/pdf'),
        ])->assertRedirect($onboarding)->assertSessionHas('success')->assertSessionHasNoErrors();

        $form = PreTenancyForm::sole();
        $submission->refresh();
        $this->assertSame('pre_tenancy_form_completed', $submission->status);
        $this->assertTrue($submission->preTenancyFormCompleted());
        foreach ([$form->data, $submission->pre_tenancy_form_data] as $saved) {
            $this->assertSame($citizen, $saved['main']['visa_type']);
            $this->assertSame(['valid_id'], array_keys($saved['documents']));
            Storage::disk('local')->assertExists($saved['documents']['valid_id']['path']);
        }
        $this->assertCount(2, Storage::disk('local')->allFiles());

        $this->actingAs($this->user());
        foreach (["/portal/accommodation/forms/pre-tenancy/{$form->id}", "/portal/accommodation/applications/{$submission->id}/pre-tenancy"] as $base) {
            $this->get("$base/valid_id/download")->assertDownload('id.pdf');
            $this->get("$base/visa/download")->assertNotFound();
        }
    }

    public function test_pre_tenancy_visa_holders_still_need_and_can_save_both_documents(): void
    {
        Storage::fake('local');
        Notification::fake();
        $submission = $this->submission(['status' => 'pre_tenancy_form_sent']);
        $general = '/apply/pre-tenancy';
        $onboarding = '/pre-tenancy/'.$submission->ensurePublicToken();
        $payload = $this->preTenancyPayload('Permanent Resident Visa');

        foreach ([$general, $onboarding] as $url) {
            $this->postJson($url, [
                ...$payload, 'valid_id' => UploadedFile::fake()->create('id.pdf', 5, 'application/pdf'),
            ])->assertUnprocessable()->assertJsonValidationErrors('visa');
            $this->from($url)->post($url, [
                ...$payload, 'valid_id' => UploadedFile::fake()->create('id.pdf', 5, 'application/pdf'),
                'visa' => UploadedFile::fake()->create('visa.pdf', 5, 'application/pdf'),
            ])->assertRedirect($url)->assertSessionHas('success')->assertSessionHasNoErrors();
        }

        foreach ([PreTenancyForm::sole()->data, $submission->fresh()->pre_tenancy_form_data] as $saved) {
            $this->assertSame('Permanent Resident Visa', $saved['main']['visa_type']);
            $this->assertSame('visa.pdf', $saved['documents']['visa']['name']);
            Storage::disk('local')->assertExists([$saved['documents']['valid_id']['path'], $saved['documents']['visa']['path']]);
        }
    }

    public function test_pre_tenancy_keeps_each_tenants_documents_separate_and_waives_only_the_citizens_visa(): void
    {
        $this->withoutVite();
        Storage::fake('local');
        Notification::fake();
        $submission = $this->submission(['status' => 'pre_tenancy_form_sent']);
        $visaType = 'Permanent Resident Visa';
        $uploadUrl = '/apply/pre-tenancy/occupant-document';
        // A browser sends the same session cookie for uploads and the final submission.
        $this->withCredentials()->withCookie(config('session.cookie'), \Illuminate\Support\Str::random(40));
        $this->postJson($uploadUrl, [
            'applicant' => (string) \Illuminate\Support\Str::uuid(), 'kind' => 'valid_id',
            'file' => UploadedFile::fake()->create('invalid.txt', 5, 'text/plain'),
        ])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->postJson($uploadUrl, [
            'applicant' => (string) \Illuminate\Support\Str::uuid(), 'kind' => 'valid_id',
            'file' => UploadedFile::fake()->create('oversized.pdf', 20481, 'application/pdf'),
        ])->assertUnprocessable()->assertJsonValidationErrors('file');
        foreach (['/apply/pre-tenancy', '/pre-tenancy/'.$submission->ensurePublicToken()] as $url) {
            $adult = (string) \Illuminate\Support\Str::uuid();
            $minor = (string) \Illuminate\Support\Str::uuid();
            $upload = function (string $applicant, string $kind, string $filename) use ($uploadUrl): string {
                return $this->postJson($uploadUrl, [
                    'applicant' => $applicant, 'kind' => $kind,
                    'file' => UploadedFile::fake()->create($filename, 5, 'application/pdf'),
                ])->assertOk()->assertJsonPath('name', $filename)->json('token');
            };
            $adultId = $upload($adult, 'valid_id', 'adult-id.pdf');
            $adultVisa = $upload($adult, 'visa', 'adult-visa.pdf');
            $minorId = $upload($minor, 'valid_id', 'minor-id.pdf');
            $minorExtraVisa = $upload($minor, 'visa', 'unneeded-minor-visa.pdf');
            $payload = array_replace($this->preTenancyPayload($visaType), [
                'valid_id' => UploadedFile::fake()->create('main-id.pdf', 5, 'application/pdf'),
                'visa' => UploadedFile::fake()->create('main-visa.pdf', 5, 'application/pdf'),
                'has_additional_occupants' => 'yes',
                'occupants' => [
                    ['document_key' => $adult, 'full_name' => 'Adult Applicant', 'visa_type' => $visaType],
                    ['document_key' => $minor, 'full_name' => 'Minor Applicant', 'visa_type' => 'New Zealand citizen', 'dob' => now()->subYears(12)->toDateString()],
                ],
            ]);

            $this->postJson($url, $payload)->assertUnprocessable()
                ->assertJsonValidationErrors(['occupants.0.valid_id', 'occupants.0.visa', 'occupants.1.valid_id'])
                ->assertJsonMissingValidationErrors('occupants.1.visa');
            $payload['occupants'][0]['valid_id'] = $minorId;
            $payload['occupants'][0]['visa'] = $adultVisa;
            $payload['occupants'][1]['valid_id'] = $minorId;
            $payload['occupants'][1]['visa'] = $minorExtraVisa;
            $this->postJson($url, $payload)->assertUnprocessable()
                ->assertJsonValidationErrors(['occupants.0.valid_id'])
                ->assertJsonMissingValidationErrors(['occupants.1.valid_id', 'occupants.1.visa']);
            $payload['occupants'][0]['valid_id'] = $adultId;
            $this->from($url)->post($url, $payload)->assertRedirect($url)->assertSessionHas('success')->assertSessionHasNoErrors();
        }

        $form = PreTenancyForm::sole();
        $onboardingPath = "/portal/accommodation/applications/{$submission->id}";
        $generalPath = "/portal/accommodation/forms/pre-tenancy/{$form->id}";
        foreach ([$form->data, $submission->fresh()->pre_tenancy_form_data] as $saved) {
            $this->assertSame('main-id.pdf', $saved['documents']['valid_id']['name']);
            $this->assertSame('adult-id.pdf', $saved['occupants'][0]['documents']['valid_id']['name']);
            $this->assertSame('adult-visa.pdf', $saved['occupants'][0]['documents']['visa']['name']);
            $this->assertSame('minor-id.pdf', $saved['occupants'][1]['documents']['valid_id']['name']);
            $this->assertArrayNotHasKey('visa', $saved['occupants'][1]['documents']);
            $this->assertArrayNotHasKey('document_key', $saved['occupants'][0]);
            $this->assertArrayNotHasKey('valid_id', $saved['occupants'][0]);
        }

        $this->get("$generalPath/valid_id/download?occupant=0")->assertRedirect();
        $this->actingAs(User::factory()->create(['role' => 'education']))
            ->get("$generalPath/valid_id/download?occupant=0")->assertForbidden();
        $this->actingAs($this->user());
        $this->get($generalPath)->assertInertia(fn (AssertInertia $page) => $page
            ->component('portal/accommodation/forms/PreTenancyFormDetail')
            ->where('form.data.occupants.0.documents.visa.name', 'adult-visa.pdf')
            ->where('form.data.occupants.1.documents.valid_id.name', 'minor-id.pdf'));
        $this->get($onboardingPath)->assertInertia(fn (AssertInertia $page) => $page
            ->where('submission.pre_tenancy_form_data.occupants.0.documents.visa.name', 'adult-visa.pdf'));
        foreach ([$generalPath, "$onboardingPath/pre-tenancy"] as $base) {
            $this->get("$base/valid_id/download")->assertDownload('main-id.pdf');
            $this->get("$base/valid_id/download?occupant=0")->assertDownload('adult-id.pdf');
            $this->get("$base/visa/download?occupant=0")->assertDownload('adult-visa.pdf');
            $this->get("$base/valid_id/download?occupant=1")->assertDownload('minor-id.pdf');
            $this->get("$base/visa/download?occupant=1")->assertNotFound();
            $this->get("$base/valid_id/download?occupant=2")->assertNotFound();
        }
    }

    private function preTenancyPayload(string $visaType): array
    {
        return [
            'full_legal_name' => 'Test Applicant', 'id_number' => 'ID123', 'age' => '28', 'email' => 'applicant@example.test',
            'mobile' => '0211234567', 'current_address' => '1 Test St', 'visa_type' => $visaType,
            'has_additional_occupants' => 'no', 'account_name' => 'Test Applicant', 'account_number' => '00-0000-0000000-00',
            'property_address' => '2 Test St', 'move_in_date' => '2026-12-01', 'length_of_stay' => '6 months',
            'room_type' => 'One Single room with shared toilet and bathroom', 'rent_funding' => 'Employment / Work Income',
            'referee_name' => 'Test Referee', 'referee_phone' => '0212345678', 'referee_email' => 'referee@example.test',
        ];
    }

    /** Public form payload (EOI fields + booleans + consent). */
    private function fullPublic(array $o = []): array
    {
        return array_merge($this->eoi(), [
            'has_children' => false, 'has_pets' => false, 'has_rented_before' => true,
            'smokes_or_vapes' => false, 'viewing_available_7days' => true,
            'confirm_accurate' => true, 'consent_collection' => true,
        ], $o);
    }
}
