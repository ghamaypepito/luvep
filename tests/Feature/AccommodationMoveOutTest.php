<?php

namespace Tests\Feature;

use App\Models\AccommodationAgreement;
use App\Models\AccommodationMoveOut;
use App\Models\PreTenancyForm;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class AccommodationMoveOutTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/portal/accommodation/move-out';

    private function tenant(array $attributes = []): Tenant
    {
        $property = Property::create(['name' => 'Vazey Way', 'address' => '29 Vazey Way', 'rent_single' => 220, 'status' => 'available']);

        return Tenant::create($attributes + [
            'property_id' => $property->id, 'first_name' => 'Jamie', 'family_name' => 'Example',
            'email' => 'jamie@example.test', 'phone' => '0212345678', 'contract_end' => '2026-12-31',
            'contract_type' => 'fixed_term', 'current_status' => 'active', 'bond_paid_nzd' => '350.50',
        ]);
    }

    private function start(Tenant $tenant): AccommodationMoveOut
    {
        $this->post(self::URL, ['tenant_id' => $tenant->id])->assertRedirect()->assertSessionHasNoErrors();

        return AccommodationMoveOut::where('tenant_id', $tenant->id)->firstOrFail();
    }

    private function action(AccommodationMoveOut $record, string $action, array $data = [])
    {
        return $this->from(self::URL.'/'.$record->id)->post(self::URL.'/'.$record->id.'/advance', ['action' => $action] + $data);
    }

    public function test_access_search_and_reassignment_keep_a_single_owner_and_history(): void
    {
        $owners = config('accommodation_move_out.owners');
        $alaine = User::factory()->create(['role' => 'accommodation', 'email' => $owners['Alaine']]);
        $janille = User::factory()->create(['role' => 'accommodation', 'email' => $owners['Janille']]);
        $other = User::factory()->create(['role' => 'education']);
        $staff = User::factory()->create(['role' => 'accommodation']);
        $tenant = $this->tenant();

        $this->actingAs($other)->get(self::URL)->assertForbidden();
        $this->actingAs($staff)->patch(self::URL.'/automation', ['enabled' => true])->assertForbidden();
        $this->actingAs($janille)->get(self::URL.'/create')->assertOk()->assertInertia(
            fn (AssertableInertia $page) => $page->component('portal/accommodation/MoveOutStart')->where('tenants.0.id', $tenant->id)
        );
        $record = $this->start($tenant);
        $this->start($tenant);
        $this->assertSame(1, AccommodationMoveOut::count());
        $this->actingAs($other)->post(self::URL.'/'.$record->id.'/advance', ['action' => 'check_in'])->assertForbidden();

        $this->actingAs($janille)->patch(self::URL.'/'.$record->id.'/assignee', ['assignee_id' => $other->id])->assertInvalid(['assignee_id']);
        foreach ([$alaine, $janille] as $owner) {
            $this->patch(self::URL.'/'.$record->id.'/assignee', ['assignee_id' => $owner->id])->assertSessionHasNoErrors();
        }

        foreach (['Jamie Example', 'jamie@example.test', '0212345678'] as $search) {
            $this->get(self::URL.'?'.http_build_query(['search' => $search, 'assignee' => 'mine', 'view' => 'pipeline', 'queue' => 'check-ins']))
                ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('portal/accommodation/MoveOutIndex')->has('records.data', 1)
                    ->where('records.data.0.assigneeId', $janille->id));
        }
        $this->get(self::URL.'?assignee=Alaine')->assertInertia(fn (AssertableInertia $page) => $page->has('records.data', 0));
        $this->get(self::URL.'/'.$record->id)->assertInertia(fn (AssertableInertia $page) => $page->has('events', 3)
            ->where('events.2.details.from_owner', 'Alaine')->where('events.2.details.to_owner', 'Janille')
            ->missing('record.passport_number'));
    }

    public function test_automation_honors_both_switches_and_skips_changed_or_manually_sent_records(): void
    {
        $this->travelTo(Carbon::parse('2026-11-30 09:00', 'Pacific/Auckland'));
        Event::fake([MessageSent::class]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $due = $this->start($this->tenant());
        $manual = $this->start($this->tenant(['email' => 'manual@example.test']));
        $paused = $this->start($this->tenant(['email' => 'paused@example.test']));
        $changed = $this->start($this->tenant(['email' => 'changed@example.test']));
        $missed = $this->start($this->tenant(['contract_end' => '2026-12-29']));
        $this->assertSame('2026-11-30', $due->check_in_on->toDateString());

        $this->patch(self::URL.'/'.$paused->id.'/automation', ['enabled' => false])->assertSessionHasNoErrors();
        $this->artisan('accommodation:send-move-out-emails')->assertSuccessful();
        Event::assertNotDispatched(MessageSent::class);
        $this->action($manual, 'check_in')->assertSessionHasNoErrors();
        $this->patch(self::URL.'/automation', ['enabled' => true])->assertSessionHasNoErrors();
        $this->action($changed, 'confirm_move', ['move_out_on' => '2026-12-07', 'notes' => 'Tenant called.'])->assertSessionHasNoErrors();
        $this->get(self::URL.'/'.$changed->id)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('actions', ['confirm_move', 'remind', 'inspect']));
        $this->action($changed, 'renew', ['notes' => 'Tenant renewed instead.'])->assertInvalid(['action']);
        $this->put('/portal/accommodation/tenants/'.$changed->tenant_id.'/pathway', [
            'pathway' => 'renewal', 'stage' => 'pre_tenancy_form', 'expected_record_id' => $changed->id,
        ])->assertSessionHasNoErrors();
        $renewal = AccommodationMoveOut::activePathway('renewal')->where('tenant_id', $changed->tenant_id)->sole();
        $this->action($renewal, 'resend_renewal')->assertSessionHasNoErrors();

        $this->artisan('accommodation:send-move-out-emails')->assertSuccessful();
        $this->artisan('accommodation:send-move-out-emails')->assertSuccessful();

        Event::assertDispatchedTimes(MessageSent::class, 4);
        $this->assertSame(1, $due->events()->where('action', 'check_in')->count());
        $this->assertSame(1, $manual->events()->where('action', 'check_in')->count());
        foreach ([$paused, $missed, $changed] as $record) {
            $this->assertFalse($record->events()->whereIn('action', ['check_in', 'remind'])->exists());
        }
        $this->assertNotNull($changed->fresh()->closed_at);
        $this->assertNotNull($changed->fresh()->reminder_on);
        $this->assertNull($renewal->fresh()->reminder_on);
    }

    public function test_move_out_requires_resolution_confirmation_and_proof_and_emails_once(): void
    {
        Event::fake([MessageSent::class]);
        Storage::fake('tenant_private');
        $this->travelTo(Carbon::parse('2026-11-30 09:00', 'Pacific/Auckland'));
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $tenant = $this->tenant();
        $record = $this->start($tenant);

        $this->action($record, 'check_in')->assertSessionHasNoErrors();
        $this->action($record, 'check_in')->assertInvalid(['action']);
        $this->action($record, 'confirm_move', ['move_out_on' => '2026-12-15'])->assertSessionHasNoErrors();
        $this->action($record, 'remind')->assertInvalid(['action']);
        $this->patch(self::URL.'/automation', ['enabled' => true])->assertSessionHasNoErrors();
        $this->action($record, 'confirm_move', ['move_out_on' => '2026-12-16', 'notes' => 'Agreed new date.'])->assertSessionHasNoErrors();

        $this->travelTo(Carbon::parse('2026-12-08 09:00', 'Pacific/Auckland'));
        $this->artisan('accommodation:send-move-out-emails')->assertSuccessful();
        $this->assertSame('decision', $record->fresh()->stage);
        $this->travelTo(Carbon::parse('2026-12-09 09:00', 'Pacific/Auckland'));
        $this->artisan('accommodation:send-move-out-emails')->assertSuccessful();
        $this->artisan('accommodation:send-move-out-emails')->assertSuccessful();
        $this->assertSame('reminded', $record->fresh()->stage);
        $this->assertSame(1, $record->events()->where('action', 'remind')->count());

        $this->action($record, 'inspect', ['notes' => 'Check carpet.'])->assertInvalid(['action']);
        $this->travelTo(Carbon::parse('2026-12-16 12:00', 'Pacific/Auckland'));
        $this->post('/portal/accommodation/tenants/'.$tenant->id.'/vacate', ['vacate_date' => '2026-12-16'])->assertSessionHasNoErrors();
        $this->action($record, 'inspect', ['notes' => 'Check carpet.', 'files' => [UploadedFile::fake()->image('room.jpg')]])->assertSessionHasNoErrors();
        $this->action($record, 'feedback', ['notes' => 'Carpet needs cleaning.', 'work_needed' => true, 'proposed_charge' => '50.25'])->assertSessionHasNoErrors();
        $statement = ['bond' => '350.50', 'deductions' => [['item' => 'Carpet cleaning', 'amount' => '50.25']]];
        $this->action($record, 'statement', $statement)->assertInvalid(['action']);
        $this->action($record, 'resolve', ['response' => 'Agreed by email.', 'resolution' => 'Cleaning complete.'])->assertSessionHasNoErrors();
        $this->action($record, 'statement', ['bond' => '40.00'] + $statement)->assertInvalid(['action']);
        $this->action($record, 'statement', $statement)->assertSessionHasNoErrors();
        $this->assertSame(30025, $record->events()->where('action', 'statement')->firstOrFail()->details['refund_cents']);
        $this->action($record, 'refund', ['reference' => 'Test transfer'])->assertInvalid(['action']);
        $this->action($record, 'accept', ['response' => 'Confirmed the statement by email.'])->assertSessionHasNoErrors();
        $this->action($record, 'refund', ['reference' => 'Test transfer'])->assertInvalid(['action']);
        $this->action($record, 'refund', ['reference' => 'Test transfer', 'files' => [UploadedFile::fake()->create('proof.pdf', 1, 'application/pdf')]])
            ->assertSessionHasNoErrors();
        $refund = $record->events()->where('action', 'refund')->firstOrFail();
        $this->get(self::URL.'/'.$record->id.'/files/'.$refund->id.'/0')->assertDownload('proof.pdf');
        $differentRecord = $this->start($this->tenant());
        $this->get(self::URL.'/'.$differentRecord->id.'/files/'.$refund->id.'/0')->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'education']))->get(self::URL.'/'.$record->id.'/files/'.$refund->id.'/0')->assertForbidden();
        $this->actingAs($admin)->action($record, 'close_move')->assertSessionHasNoErrors();
        $this->action($record, 'close_move')->assertInvalid(['action']);
        $this->assertNotNull($record->fresh()->closed_at);
        $this->assertSame('350.50', $tenant->fresh()->bond_paid_nzd);
        Event::assertDispatchedTimes(MessageSent::class, 7);
        Event::assertDispatched(MessageSent::class, fn (MessageSent $event) => $event->message->getSubject() === 'Your Exalt move-out is complete'
            && $event->message->getAttachments()[0]->getFilename() === 'proof.pdf');
    }

    public function test_existing_property_delete_keeps_move_out_history_readable(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'accommodation']));
        $tenant = $this->tenant();
        $record = $this->start($tenant);
        $tenant->update(['current_status' => 'vacated']);

        $this->delete('/portal/accommodation/properties/'.$tenant->property_id)->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('accommodation_properties', ['id' => $tenant->property_id]);
        $this->get(self::URL.'/'.$record->id)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('record.tenant', 'Jamie Example')->where('record.property', '29 Vazey Way')->has('events', 1)->has('actions', 0));
    }

    public function test_renewal_links_the_form_and_files_the_signed_agreement_on_the_existing_tenant(): void
    {
        Event::fake([MessageSent::class]);
        Storage::fake('tenant_private');
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-09 12:00', 'Pacific/Auckland'));
        $staff = User::factory()->create(['role' => 'accommodation']);
        $this->actingAs($staff);
        $tenant = $this->tenant();
        Storage::disk('local')->put('signed/original.pdf', 'Test agreement fixture');
        $agreement = AccommodationAgreement::create([
            'agreement_type' => 'standard_flatmate', 'tenant_id' => $tenant->id, 'property_id' => $tenant->property_id,
            'client_name' => $tenant->display_name, 'property_address' => '29 Vazey Way',
            'status' => 'signed', 'signed_pdf_path' => 'signed/original.pdf',
            'data' => ['tenancy' => ['end_date' => '2026-12-31']],
        ]);
        $record = $this->start($tenant);
        $this->assertSame($agreement->id, $record->agreement_id);
        $detail = self::URL.'/'.$record->id;
        $this->post(self::URL, ['tenant_id' => $tenant->id, 'renewals' => 'pipeline'])
            ->assertRedirect($detail.'?renewals=pipeline');
        $review = fn () => ['files' => [UploadedFile::fake()->create('agreement-for-signing.pdf', 1, 'application/pdf')]];
        $this->get(self::URL.'?renewals=pipeline')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('records.data.0.id', $record->id)->where('renewalLabels.check_in', 'Check in about your tenancy'));
        $this->get($detail.'?renewals=pipeline')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('actions', ['check_in', 'renew'])->where('renewalView', 'pipeline'));
        $this->get($detail)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('actions', ['check_in', 'renew', 'confirm_move']));
        $this->action($record, 'check_in')->assertSessionHasNoErrors();
        $checkIn = Event::dispatched(MessageSent::class)->last()[0]->message;
        $this->assertSame('Check in about your tenancy', $checkIn->getSubject());
        $this->assertSame(config('accommodation.mail.staff_copy'), $checkIn->getCc()[0]->getAddress());
        $this->assertStringContainsString('coming to an end on 31 December 2026', $checkIn->getTextBody());

        $this->action($record, 'renew', ['notes' => 'Tenant replied asking for another 12 months.'])->assertSessionHasNoErrors();
        $message = Event::dispatched(MessageSent::class)->last()[0]->message;
        $this->assertSame($tenant->email, $message->getTo()[0]->getAddress());
        $this->assertSame('Thank you for choosing to renew', $message->getSubject());
        $this->assertSame([], $message->getCc());
        $this->assertStringContainsString('please complete the pre-tenancy form', $message->getTextBody());
        $this->action($record, 'send_renewal_agreement', $review())->assertInvalid(['action']);
        $this->assertSame(1, preg_match('~/apply/tenancy-renewal/[A-Za-z0-9]{64}~', $message->getTextBody(), $match));
        $link = $match[0];
        $this->assertStringNotContainsString($link, $record->events()->where('action', 'renew')->firstOrFail()->details['email']['body']);
        $dashboard = '/portal/accommodation/dashboard';
        $pending = self::URL.'?renewals=pending';
        $this->get($dashboard)->assertInertia(fn (AssertableInertia $page) => $page->where('pendingRenewals', 0));
        $this->get($pending)->assertInertia(fn (AssertableInertia $page) => $page->has('records.data', 0));

        $payload = fn () => [
            'full_legal_name' => 'Jamie Example', 'id_number' => 'TEST-ID', 'age' => '29', 'email' => 'changed@example.test',
            'mobile' => '0220000000', 'current_address' => 'Test address', 'visa_type' => 'New Zealand citizen',
            'has_additional_occupants' => 'no', 'valid_id' => UploadedFile::fake()->create('id.pdf', 1, 'application/pdf'),
            'account_name' => 'Test account', 'account_number' => 'Test account number', 'property_address' => '29 Vazey Way',
            'move_in_date' => '2027-01-01', 'length_of_stay' => '12 months',
            'room_type' => 'One Single room with shared toilet and bathroom', 'rent_funding' => 'Savings',
            'referee_name' => 'Test referee', 'referee_phone' => '0200000000', 'referee_email' => 'referee@example.test',
        ];
        $this->app['auth']->forgetGuards();
        $this->get($link)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('renewal', true)->where('completed', false)->missing('prefill.email'));
        $this->post($link, ['property_address' => 'Wrong property'] + $payload())->assertInvalid(['property_address']);
        $this->assertDatabaseCount('pre_tenancy_forms', 0);
        $this->post($link, $payload())->assertRedirect();
        $this->post($link, $payload())->assertRedirect();
        $this->get($link)->assertInertia(fn (AssertableInertia $page) => $page->where('completed', true));
        $form = PreTenancyForm::sole();
        $this->assertSame($record->id, $form->renewal_move_out_id);
        $this->assertSame($form->id, $record->fresh()->renewal_form_id);
        $this->assertSame('jamie@example.test', $tenant->fresh()->email);
        $this->assertNull(app(\App\Services\Accommodation\AgreementBuilder::class)->resolve('general', $form->id));
        $this->assertDatabaseCount('accommodation_tenants', 1);

        $this->actingAs($staff);
        $this->get($dashboard)->assertInertia(fn (AssertableInertia $page) => $page->where('pendingRenewals', 1));
        $this->get($pending)->assertInertia(fn (AssertableInertia $page) => $page->has('records.data', 1)
            ->where('records.data.0.tenantId', $tenant->id)->where('records.data.0.renewalFormId', $form->id));
        $this->get($detail.'?renewals=pending')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('actions', ['send_renewal_agreement', 'complete_renewal'])->where('record.renewalAgreementSent', false));
        $this->action($record, 'send_renewal_agreement')->assertInvalid(['files']);
        $this->action($record, 'send_renewal_agreement', $review())->assertSessionHasNoErrors();
        $message = Event::dispatched(MessageSent::class)->last()[0]->message;
        $this->assertSame('Your new agreement is ready to sign', $message->getSubject());
        $this->assertSame([], $message->getCc());
        $this->assertStringContainsString('Thank you for completing the pre-tenancy form.', $message->getTextBody());
        $this->assertSame($tenant->email, $message->getTo()[0]->getAddress());
        $this->assertSame('agreement-for-signing.pdf', $message->getAttachments()[0]->getFilename());
        $this->assertNull($record->fresh()->closed_at);
        $this->assertSame($agreement->id, $record->fresh()->agreement_id);
        $this->assertDatabaseCount('accommodation_tenants', 1);
        $this->action($record, 'send_renewal_agreement', $review())->assertInvalid(['action']);
        $this->get($detail.'?renewals=pending')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('actions', ['complete_renewal'])->where('record.renewalAgreementSent', true));
        $signed = fn () => ['reference' => 'Renewal 2027', 'files' => [1 => UploadedFile::fake()->create('renewal.pdf', 1, 'application/pdf')]];
        $this->action($record, 'complete_renewal', $signed())->assertInvalid(['action']);
        $this->post('/portal/accommodation/tenants/'.$tenant->id.'/renew', [
            'new_contract_start' => '2027-01-01', 'new_contract_end' => '2027-12-31',
        ])->assertSessionHasNoErrors();
        $this->action($record, 'complete_renewal', $signed())->assertSessionHasNoErrors();
        $this->assertNotNull($record->fresh()->closed_at);
        $this->assertSame($agreement->id, $record->fresh()->agreement_id);
        Storage::disk('local')->assertExists($agreement->signed_pdf_path);
        $document = $tenant->documents()->sole();
        $this->assertSame('tenancy_agreement', $document->category);
        $this->assertSame($staff->id, $document->uploaded_by);
        Storage::disk('tenant_private')->assertExists($document->path);
        $this->action($record, 'complete_renewal', $signed())->assertInvalid(['action']);
        $this->assertSame(1, $tenant->documents()->count());
        $this->get($dashboard)->assertInertia(fn (AssertableInertia $page) => $page->where('pendingRenewals', 0));
        $this->get($pending)->assertInertia(fn (AssertableInertia $page) => $page->has('records.data', 0));
        $this->get(self::URL.'/'.$record->id)->assertInertia(fn (AssertableInertia $page) => $page->where('record.closed', true)
            ->where('events.5.details.tenant_document_id', $document->id));
        $this->get($link)->assertNotFound();
        $this->assertSame('350.50', $tenant->fresh()->bond_paid_nzd);
        Event::assertDispatchedTimes(MessageSent::class, 3);
    }

    public function test_public_renewal_request_goes_to_staff_without_creating_a_lead_or_tenant(): void
    {
        $this->withoutVite();
        $tenant = $this->tenant();
        $public = '/accommodation/expression-of-interest-hot';
        $queue = '/portal/accommodation/renewals/requests';
        $details = ['name' => 'Jamie Example', 'email' => $tenant->email, 'phone' => '0212345678', 'property' => '29 Vazey Way'];
        $this->from($public)->post('/accommodation/renewal-request', $details)
            ->assertRedirect($public)->assertSessionHas('success', 'Your renewal request was received. The Accommodation team will follow up.');
        $this->get($queue)->assertRedirect();
        $this->assertDatabaseCount('accommodation_tenants', 1);
        $this->assertDatabaseCount('accommodation_eoi_submissions', 0);
        $this->assertDatabaseCount('accommodation_move_outs', 0);
        $this->assertDatabaseCount('accommodation_renewal_requests', 1);
        $staff = User::factory()->create(['role' => 'accommodation']);
        $this->actingAs($staff)->get($queue)->assertInertia(fn (AssertableInertia $page) => $page
            ->has('requests.data', 1)->where('requests.data.0.email', $tenant->email));
        $record = $this->start($tenant);
        Event::fake([MessageSent::class]);
        $this->action($record, 'renew', ['notes' => 'Verified public request against the tenant record.'])->assertSessionHasNoErrors();
        $message = Event::dispatched(MessageSent::class)->last()[0]->message;
        $this->assertSame($tenant->email, $message->getTo()[0]->getAddress());
        $this->assertStringContainsString('/apply/tenancy-renewal/', $message->getTextBody());
        $this->from($queue)->post($queue.'/1/review')->assertRedirect($queue);
        $this->get($queue)->assertInertia(fn (AssertableInertia $page) => $page->has('requests.data', 0));
        $this->assertDatabaseHas('accommodation_renewal_requests', ['reviewed_by' => $staff->id]);
        $this->assertDatabaseCount('accommodation_tenants', 1);
        $this->assertDatabaseCount('accommodation_eoi_submissions', 0);
    }

    public function test_profile_and_pipeline_share_stages_and_switch_preserves_history_without_sending_email(): void
    {
        $this->withoutVite();
        Event::fake([MessageSent::class]);
        $staff = User::factory()->create(['role' => 'accommodation']);
        $first = $this->tenant(['first_name' => 'Renewal Test']);
        $second = $this->tenant(['first_name' => 'Move-Out Test']);
        $profile = "/portal/accommodation/tenants/{$first->id}";
        $moveProfile = "/portal/accommodation/tenants/{$second->id}";
        $renewals = '/portal/accommodation/renewals';
        $this->actingAs($staff);

        $this->from($profile)->put("$profile/pathway", [
            'pathway' => 'renewal', 'stage' => 'one_week_reminder', 'expected_record_id' => null,
        ])->assertInvalid(['stage']);
        $this->assertDatabaseCount('accommodation_move_outs', 0);
        $input = ['pathway' => 'renewal', 'stage' => 'pre_tenancy_form', 'expected_record_id' => null];
        $this->from($profile)->put("$profile/pathway", $input)->assertSessionHasNoErrors();
        $this->from($profile)->put("$profile/pathway", $input)->assertSessionHasNoErrors();
        $renewal = AccommodationMoveOut::where('tenant_id', $first->id)->sole();
        $this->assertSame(1, $renewal->events()->count());
        $this->from($moveProfile)->put("$moveProfile/pathway", [
            'pathway' => 'move_out', 'stage' => 'move_information', 'expected_record_id' => null,
        ])->assertSessionHasNoErrors();
        $move = AccommodationMoveOut::where('tenant_id', $second->id)->sole();

        $this->get($renewals)->assertInertia(fn (AssertableInertia $page) => $page
            ->has('records.data', 1)->where('records.data.0.id', $renewal->id)->where('records.data.0.pipelineStage', 'pre_tenancy_form')
            ->where('stages', AccommodationMoveOut::PATHWAYS['renewal']));
        $this->get(self::URL)->assertInertia(fn (AssertableInertia $page) => $page
            ->has('records.data', 1)->where('records.data.0.id', $move->id)->where('stages', AccommodationMoveOut::PATHWAYS['move_out']));
        $this->get('/portal/accommodation/dashboard')->assertInertia(fn (AssertableInertia $page) =>
            $page->where('pipelineCounts', ['renewals' => 1, 'moveOuts' => 1]));
        $this->from($renewals)->patch(self::URL."/{$renewal->id}/stage", ['stage' => 'agreement'])->assertSessionHasNoErrors();
        $this->get("$renewals?stage=agreement")->assertInertia(fn (AssertableInertia $page) =>
            $page->has('records.data', 1)->where('records.data.0.id', $renewal->id));
        $this->get($profile)->assertInertia(fn (AssertableInertia $page) => $page->where('activePathway.stage', 'agreement'));
        $this->from($profile)->patch(self::URL."/{$renewal->id}/stage", ['stage' => 'signed_agreement'])->assertSessionHasNoErrors();
        $this->get($renewals)->assertInertia(fn (AssertableInertia $page) => $page->where('records.data.0.pipelineStage', 'signed_agreement'));

        $switch = ['pathway' => 'move_out', 'stage' => 'one_week_reminder', 'expected_record_id' => $renewal->id];
        $this->from($profile)->put("$profile/pathway", $switch)->assertSessionHasNoErrors();
        $this->from($profile)->put("$profile/pathway", $switch)->assertSessionHasNoErrors();
        $new = AccommodationMoveOut::activePathway('move_out')->where('tenant_id', $first->id)->sole();
        $this->assertNotSame($renewal->id, $new->id);
        $this->assertNotNull($renewal->fresh()->closed_at);
        $this->assertSame('renewal', $renewal->fresh()->decision);
        $this->assertSame(['pathway_started', 'pathway_stage_changed', 'pathway_stage_changed', 'pathway_closed'], $renewal->events()->orderBy('id')->pluck('action')->all());
        $this->assertSame(1, $new->events()->count());
        $this->patch(self::URL."/{$renewal->id}/stage", ['stage' => 'agreement'])->assertStatus(422);
        $this->get("$renewals?scope=history")->assertInertia(fn (AssertableInertia $page) =>
            $page->where('records.data.0.id', $renewal->id)->where('records.data.0.closed', true));
        $this->get($profile)->assertInertia(fn (AssertableInertia $page) => $page->where('activePathway.id', $new->id));
        $this->get('/portal/accommodation/dashboard')->assertInertia(fn (AssertableInertia $page) =>
            $page->where('pipelineCounts', ['renewals' => 0, 'moveOuts' => 2]));
        Event::assertNotDispatched(MessageSent::class);
    }

    public function test_replacement_expired_and_cancelled_renewal_links_cannot_submit(): void
    {
        Event::fake([MessageSent::class]);
        $this->actingAs(User::factory()->create(['role' => 'accommodation']));
        $record = $this->start($this->tenant());
        $this->action($record, 'renew', ['notes' => 'Requested renewal.'])->assertSessionHasNoErrors();
        $link = function () {
            $text = Event::dispatched(MessageSent::class)->last()[0]->message->getTextBody();
            $this->assertSame(1, preg_match('~/apply/tenancy-renewal/[A-Za-z0-9]{64}~', $text, $match));

            return $match[0];
        };
        $old = $link();
        $record->forceFill(['renewal_token_expires_at' => now()->subMinute()])->save();
        $this->get($old)->assertNotFound();
        $this->travel(3)->minutes();
        $this->action($record, 'resend_renewal')->assertSessionHasNoErrors();
        $replacement = $link();
        $this->assertNotSame($old, $replacement);
        $this->get($replacement)->assertOk();
        $this->post($old)->assertNotFound();
        $this->action($record, 'confirm_move', ['move_out_on' => '2026-12-31', 'notes' => 'Tenant decided to move.'])->assertInvalid(['action']);
        $this->put('/portal/accommodation/tenants/'.$record->tenant_id.'/pathway', [
            'pathway' => 'move_out', 'stage' => 'move_information', 'expected_record_id' => $record->id,
        ])->assertSessionHasNoErrors();
        $this->assertNotNull($record->fresh()->closed_at);
        $this->post($replacement)->assertNotFound();
        $this->assertDatabaseCount('pre_tenancy_forms', 0);
    }
}
