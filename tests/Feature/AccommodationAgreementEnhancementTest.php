<?php

namespace Tests\Feature;

use App\Mail\AccommodationSignedCopy;
use App\Models\AccommodationAgreement;
use App\Models\EoiSubmission;
use App\Models\PreTenancyForm;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Accommodation\AgreementTerms;
use App\Services\PdfGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class AccommodationAgreementEnhancementTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a6mQAAAAASUVORK5CYII=';

    private function setupAgreement(): array
    {
        Storage::fake('local');
        Mail::fake();
        $this->withoutVite();
        $staff = User::factory()->create(['role' => 'accommodation']);
        config(['modules.accommodation_finance_accounts' => [$staff->email]]);
        $alane = User::factory()->create(['role' => 'accommodation', 'name' => 'Alane', 'email' => AgreementTerms::SIGNATORY_EMAIL, 'signature_path' => 'signatures/alane.png']);
        $image = imagecreatetruecolor(500, 80);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagestring($image, 5, 20, 25, 'SYNTHETIC TEST SIGNATURE', imagecolorallocate($image, 0, 0, 0));
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        imagedestroy($image);
        Storage::disk('local')->put($alane->signature_path, $bytes);
        $property = Property::create(['name' => 'Synthetic House', 'address' => 'Synthetic address', 'is_active' => true, 'total_rooms' => 2]);
        $source = PreTenancyForm::create(['full_legal_name' => 'Synthetic Tenant', 'email' => 'source@example.test', 'submitted_at' => now(), 'data' => []]);
        $data = [
            'property_id' => $property->id, 'notes' => "Special <script>text</script>\nSecond line",
            'subtenants' => [['first_name' => 'Synthetic', 'last_name' => 'Tenant', 'email' => 'tenant@example.test', 'dob' => '1980-03-11']],
            'tenancy' => ['commence_date' => '2026-11-18', 'move_in_date' => '2026-11-18', 'duration' => 1, 'duration_unit' => 'months', 'weekly_rent' => '700', 'utility_option' => '2', 'bill_coordinator' => 'Synthetic Tenant'],
            'costs' => ['bond' => '700', 'deposit' => '700', 'advance_weeks' => 1, 'total_move_in' => '1.00'],
        ];
        $this->actingAs($staff);

        return [$staff, $alane, $property, $source, $data];
    }

    private function generate($source, array $data, string $type = 'standard_flatmate'): AccommodationAgreement
    {
        $this->post('/portal/accommodation/forms/agreements/generate', [
            'source' => 'general', 'source_id' => $source->id, 'agreement_type' => $type, 'data' => $data,
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');

        return AccommodationAgreement::latest('id')->firstOrFail();
    }

    private function fakeSignedPdf(): void
    {
        $this->mock(PdfGenerator::class, function ($mock) {
            $mock->shouldReceive('renderToFile')->andReturnUsing(function ($html, $path) {
                $this->assertStringContainsString('Notes / Special Conditions', $html);
                $this->assertStringContainsString(AgreementTerms::SIGNATORY, $html);
                $this->assertSameSectionOrder($html, ['>Terms &amp; Conditions</h2>', '>House Rules</h2>', '>Sub-Tenant 1 Details</div>',
                    '>Accommodation Information Declaration</h2>', '>Signatures</h2>', 'alt="Exalt Property Admin signature"']);
                preg_match('/Declared at(.*?)Before me/s', $html, $declaration);
                $this->assertStringNotContainsString('<img', $declaration[1]);
                Storage::disk('local')->put($path, '%PDF-synthetic-signed');

                return $path;
            });
        });
    }

    private function assertSameSectionOrder(string $html, array $headings): void
    {
        $previous = -1;
        foreach ($headings as $heading) {
            $position = strpos($html, $heading);
            $this->assertNotFalse($position, $heading);
            $this->assertGreaterThan($previous, $position, $heading);
            $this->assertSame(1, substr_count($html, $heading), $heading);
            $previous = $position;
        }
    }

    private function sign(AccommodationAgreement $agreement)
    {
        return $this->post('/agreement/'.$agreement->signingCredential().'/sign', [
            'signer_name' => 'Synthetic Tenant', 'signature_data' => self::PNG, 'terms_accepted' => true,
        ]);
    }

    private function preTenancyPayload(): array
    {
        return [
            'full_legal_name' => 'Synthetic Applicant', 'id_number' => 'TEST', 'age' => '30',
            'email' => 'applicant@example.test', 'mobile' => '000', 'current_address' => 'Synthetic address',
            'has_additional_occupants' => 'no', 'valid_id' => UploadedFile::fake()->create('id.pdf', 10, 'application/pdf'),
            'visa' => UploadedFile::fake()->create('visa.pdf', 10, 'application/pdf'),
            'account_name' => 'Synthetic', 'account_number' => '123', 'property_address' => 'Synthetic property',
            'move_in_date' => '2026-12-01', 'length_of_stay' => '3 months',
            'room_type' => 'One Single room with shared toilet and bathroom', 'rent_funding' => 'Savings',
            'referee_name' => 'Synthetic Referee', 'referee_phone' => '000', 'referee_email' => 'referee@example.test',
        ];
    }

    public function test_linked_bank_details_appear_only_under_the_primary_applicant_in_all_agreement_types(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        $bank = ['account_name' => 'Synthetic <Primary> Holder', 'account_number' => '00-0000-0000000-00'];
        $source->update(['data' => ['bank' => $bank]]);
        $data['subtenants'][0]['bank_details'] = ['account_number' => 'untrusted-primary'];
        $data['subtenants'][] = [
            'first_name' => 'Co', 'last_name' => 'Tenant', 'email' => 'co@example.test', 'dob' => '1990-04-03',
            'bank_details' => ['account_number' => 'untrusted-co-tenant'],
        ];
        $data['bank'] = ['particular' => 'Rent reference for primary', 'reference' => 'Synthetic property'];

        foreach (array_keys(AccommodationAgreement::TYPES) as $type) {
            $preview = $this->postJson('/portal/accommodation/forms/agreements/preview', [
                'agreement_type' => $type, 'source' => 'general', 'source_id' => $source->id, 'data' => $data,
            ])->assertOk()->assertJsonMissingPath('data.subtenants.0.bank_details');
            $this->assertSameSectionOrder($preview->json('html'), [
                '>Sub-Tenant 1 Details</div>', '>Bank Details</th>', $bank['account_number'], '>Sub-Tenant 2 Details</div>',
            ]);
            $this->assertStringContainsString('Synthetic &lt;Primary&gt; Holder', $preview->json('html'));
            $this->assertStringNotContainsString('untrusted-', $preview->json('html'));
            $this->assertStringContainsString('Rent reference for primary', $preview->json('html'));

            $agreement = $this->generate($source, $data, $type);
            $this->assertSame($bank, $agreement->data['subtenants'][0]['bank_details']);
            $this->assertArrayNotHasKey('bank_details', $agreement->data['subtenants'][1]);
            $pdf = (new Parser)->parseContent(Storage::disk('local')->get($agreement->pdf_path))->getText();
            $this->assertStringContainsString($bank['account_number'], $pdf);
            $this->assertStringNotContainsString('untrusted-', $pdf);
        }

        $root = '/portal/accommodation/forms/agreements/'.$agreement->id;
        $source->update(['data' => ['bank' => ['account_number' => 'changed-after-issue']]]);
        $edit = $this->getJson($root.'/edit')->assertOk()->assertJsonMissingPath('data.subtenants.0.bank_details');
        $this->post($root.'/revise', ['version' => 1, 'data' => $edit->json('data')])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($bank, $agreement->fresh()->data['subtenants'][0]['bank_details']);
    }

    public function test_onboarding_uses_its_own_bank_details_and_missing_source_details_stay_blank(): void
    {
        [, , $property, $general, $data] = $this->setupAgreement();
        $general->update(['data' => ['bank' => ['account_number' => 'unrelated-source']]]);
        $onboarding = $this->onboardingSource($property);
        $onboarding->update([
            'pre_tenancy_form_data' => ['bank' => ['account_name' => 'Onboarding Fixture', 'account_number' => '00-1111-0000000-00']],
        ]);
        $payload = ['agreement_type' => 'standard_flatmate', 'source' => 'onboarding', 'source_id' => $onboarding->id, 'data' => $data];
        $preview = $this->postJson('/portal/accommodation/forms/agreements/preview', $payload)->assertOk();
        $this->assertStringContainsString('00-1111-0000000-00', $preview->json('html'));
        $this->assertStringNotContainsString('unrelated-source', $preview->json('html'));

        $onboarding->update(['pre_tenancy_form_data' => []]);
        $preview = $this->postJson('/portal/accommodation/forms/agreements/preview', $payload)->assertOk();
        $this->assertStringContainsString('>Bank Details</th>', $preview->json('html'));
        $this->assertStringNotContainsString('00-1111-0000000-00', $preview->json('html'));
        $this->assertStringNotContainsString('unrelated-source', $preview->json('html'));

        $visitor = User::factory()->create(['role' => 'education', 'portal_access' => ['accommodation']]);
        $this->actingAs($visitor)->postJson('/portal/accommodation/forms/agreements/preview', $payload)->assertForbidden();
    }

    public function test_welcome_packages_use_the_submitted_snapshot_in_preview_pdf_and_signing_document(): void
    {
        [, , , , $data] = $this->setupAgreement();
        $this->post('/apply/pre-tenancy', $this->preTenancyPayload() + [
            'arriving_from_overseas' => 'yes', 'welcome_packages' => ['kitchenware', 'grocery', 'bedding'],
            'welcome_total' => 1,
        ])->assertRedirect()->assertSessionHas('success')->assertSessionHasNoErrors();
        $source = PreTenancyForm::latest('id')->firstOrFail();
        $snapshot = $source->data['welcome_packages'];
        $this->assertSame(600, $snapshot['total']);
        $this->assertSame([250, 150, 200], array_column($snapshot['packages'], 'price'));

        $data['welcome_packages'] = ['total' => 1, 'packages' => [['name' => 'Injected']]];
        $preview = $this->postJson('/portal/accommodation/forms/agreements/preview', [
            'source' => 'general', 'source_id' => $source->id,
            'agreement_type' => 'standard_flatmate', 'data' => $data,
        ])->assertOk()->assertJsonPath('data.welcome_packages.total', 600)->json('html');
        $this->assertSameSectionOrder($preview, [
            '>House Rules</h2>', '>Exalt Welcome Packages</h2>', '>Main Tenant [Exalt Property] Details</h3>', '>Signatures</h2>',
        ]);
        $this->assertStringContainsString('eggs (2 dozen)', $preview);
        $this->assertStringNotContainsString('Injected', $preview);

        $agreement = $this->generate($source, $data);
        $this->assertSame($snapshot, $agreement->data['welcome_packages']);
        $pdfText = (new Parser)->parseContent(Storage::disk('local')->get($agreement->pdf_path))->getText();
        $this->assertStringContainsString('EXALT WELCOME PACKAGES', $pdfText);
        $this->assertStringContainsString('600.00 NZD', $pdfText);
        $this->assertMatchesRegularExpression('/kitchen knife,\s+chopping board/', $pdfText);
        $source->update(['data' => []]);
        $signingDocument = route('agreement.sign.document', $agreement->signingCredential());
        $this->get($signingDocument)->assertOk()->assertSee('600.00 NZD')
            ->assertSeeInOrder(['House Rules', 'Exalt Welcome Packages', 'Main Tenant [Exalt Property] Details']);
        $previousLayout = $agreement->data;
        unset($previousLayout['welcome_packages_after_house_rules']);
        $agreement->update(['data' => $previousLayout]);
        $this->get($signingDocument)->assertOk()
            ->assertSeeInOrder(['House Rules', 'Main Tenant [Exalt Property] Details', 'Exalt Welcome Packages']);
        $this->assertArrayNotHasKey('welcome_packages', $this->generate($source, $data)->data);

        $source->update(['data' => ['welcome_packages' => $snapshot]]);
        $shortTermPreview = $this->postJson('/portal/accommodation/forms/agreements/preview', [
            'source' => 'general', 'source_id' => $source->id,
            'agreement_type' => 'transient_flatmate', 'data' => $data,
        ])->assertOk()->assertJsonPath('data.welcome_packages.total', 600)->json('html');
        $this->assertStringContainsString('Exalt Welcome Packages', $shortTermPreview);

        $shortTerm = $this->generate($source, $data, 'transient_flatmate');
        $this->assertSame($snapshot, $shortTerm->data['welcome_packages']);
        $this->get(route('agreement.sign.document', $shortTerm->signingCredential()))->assertOk()
            ->assertSee('Grocery Package')->assertSee('600.00 NZD');
        $this->post('/agreement/'.$shortTerm->signingCredential().'/sign', [
            'signer_name' => 'Synthetic Tenant', 'signature_data' => $shortTerm->data['admin_signature'],
            'terms_accepted' => true,
        ])->assertRedirect('/agreement/'.$shortTerm->signingCredential().'/signed');
        $signedBytes = Storage::disk('local')->get($shortTerm->fresh()->signed_pdf_path);
        $signedText = (new Parser)->parseContent($signedBytes)->getText();
        $this->assertStringContainsString('EXALT WELCOME PACKAGES', $signedText);
        $this->assertStringContainsString('600.00 NZD', $signedText);
        $this->assertGreaterThan(strpos($signedText, 'EXALT WELCOME PACKAGES'), strpos($signedText, 'SIGNATURES'));
    }

    public function test_welcome_package_selection_is_optional_and_must_be_valid_for_overseas_arrivals(): void
    {
        Storage::fake('local');
        foreach (['no' => ['grocery'], 'yes' => []] as $answer => $selection) {
            $this->post('/apply/pre-tenancy', $this->preTenancyPayload() + [
                'arriving_from_overseas' => $answer, 'welcome_packages' => $selection,
            ])->assertSessionHasNoErrors()->assertSessionHas('success');
            $this->assertSame([], PreTenancyForm::latest('id')->firstOrFail()->data['welcome_packages']['packages']);
        }
        $this->post('/apply/pre-tenancy', $this->preTenancyPayload() + [
            'arriving_from_overseas' => 'yes', 'welcome_packages' => ['grocery', 'grocery', 'unknown'],
        ])->assertSessionHasErrors(['welcome_packages.0', 'welcome_packages.2']);
        $this->assertDatabaseCount('pre_tenancy_forms', 2);
    }

    public function test_tokenized_pre_tenancy_packages_transfer_to_whole_property_agreements(): void
    {
        [, , $property, , $data] = $this->setupAgreement();
        $source = EoiSubmission::create([
            'full_legal_name' => 'Synthetic Applicant', 'email' => 'applicant@example.test', 'mobile' => '000',
            'id_number' => 'synthetic', 'visa_status' => 'Work Visa', 'nationality' => 'Synthetic',
            'preferred_name' => 'Synthetic', 'age' => 30, 'room_type_interest' => 'single',
            'tenancy_start_date' => '2026-12-01', 'stay_duration' => '3 months', 'occupants' => '1',
            'occupant_ages' => '30', 'employment_status' => 'Employed', 'current_address' => 'Synthetic',
            'current_address_duration' => '1 year', 'living_situation' => 'Renting', 'reason_for_moving' => 'Synthetic',
            'drinks_alcohol' => 'No', 'work_hours' => 'Day', 'flatmate_description' => 'Synthetic',
            'preferred_viewing_time' => 'Any', 'status' => 'pre_tenancy_form_sent', 'property_id' => $property->id,
        ]);
        $this->post('/pre-tenancy/'.$source->ensurePublicToken(), $this->preTenancyPayload() + [
            'arriving_from_overseas' => 'yes', 'welcome_packages' => ['grocery', 'bedding'],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('pre_tenancy_form_completed', $source->fresh()->status);
        $this->assertSame(350, $source->fresh()->pre_tenancy_form_data['welcome_packages']['total']);
        $this->post('/portal/accommodation/forms/agreements/generate', [
            'source' => 'onboarding', 'source_id' => $source->id, 'agreement_type' => 'whole_property', 'data' => $data,
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
        $agreement = AccommodationAgreement::sole();
        $this->assertSame(350, $agreement->data['welcome_packages']['total']);
        $this->get(route('agreement.sign.document', $agreement->signingCredential()))->assertOk()
            ->assertSee('Grocery Package')->assertSee('Bedding Essentials Package')->assertDontSee('Kitchenware Package');
    }

    public function test_revised_standard_uses_per_occupant_utilities_and_snapshots_the_amounts(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        $data['tenancy']['weekly_rent'] = '350';
        $data['tenancy']['utility_option'] = '1';
        $data['tenancy']['utility_amount'] = '40';
        $data['tenancy']['duration'] = 6;
        $data['subtenants'][] = ['first_name' => 'Second', 'last_name' => 'Tenant', 'dob' => '1981-06-07', 'email' => 'second@example.test'];
        $data['costs']['advance_weeks'] = 2;
        $preview = $this->postJson('/portal/accommodation/forms/agreements/preview', [
            'agreement_type' => 'standard_flatmate', 'data' => $data,
        ])->assertOk()->assertJsonPath('data.tenancy.weekly_utilities_total', '80.00')
            ->assertJsonPath('data.costs.bond', '430.00')->assertJsonPath('data.costs.deposit', '430.00')
            ->assertJsonPath('data.costs.rent_advance', '430.00')->assertJsonPath('data.costs.prorated_rent', '307.14')
            ->assertJsonPath('data.costs.total_move_in', '1597.14');
        $this->assertStringContainsString('Version 1 — Rent + Utilities', $preview->json('html'));
        $agreement = $this->generate($source, $data);
        $this->assertSame($preview->json('data.costs'), $agreement->data['costs']);
        $this->get(route('agreement.sign.document', $agreement->signingCredential()))->assertOk()
            ->assertSee('NZ$1,597.14')->assertSee('NZ$80.00')->assertDontSee('continued operation of the property');
        \Illuminate\Support\Facades\DB::transaction(fn () => app(\App\Services\Accommodation\SignedAgreementTenant::class)->link($agreement));
        $this->assertSame('430.00', Tenant::findOrFail($agreement->tenant_id)->weekly_total_due);
    }

    public function test_revised_standard_requires_and_prints_the_bill_coordinator_for_actual_utilities(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        $data['tenancy']['utility_option'] = '2';
        unset($data['tenancy']['bill_coordinator']);
        $this->postJson('/portal/accommodation/forms/agreements/generate', [
            'source' => 'general', 'source_id' => $source->id, 'agreement_type' => 'standard_flatmate', 'data' => $data,
        ])->assertUnprocessable()->assertJsonValidationErrors('data.tenancy.bill_coordinator');
        $data['tenancy']['bill_coordinator'] = 'Synthetic Coordinator';
        $agreement = $this->generate($source, $data);
        $this->assertNull($agreement->data['tenancy']['weekly_utilities_total']);
        $this->assertSame('700.00', $agreement->data['costs']['rent_advance']);
        $this->get(route('agreement.sign.document', $agreement->signingCredential()))->assertOk()
            ->assertSee('Designated Bill Coordinator')->assertSee('Synthetic Coordinator')
            ->assertSee('exact total amount payable')->assertDontSee('Tenant Arranges Utilities Directly');
    }

    public function test_revised_transient_charges_the_full_confirmed_stay_and_whole_property_quotes_rent_only(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        $data['tenancy'] = array_merge($data['tenancy'], [
            'commence_date' => '2026-11-16', 'move_in_date' => '2026-11-18',
            'duration' => 10, 'duration_unit' => 'days', 'weekly_rent' => '390', 'utility_option' => '1', 'utility_amount' => '70',
        ]);
        $transient = $this->generate($source, $data, 'transient_flatmate');
        $this->assertSame('2026-11-16', $transient->data['costs']['rent_advance_from']);
        $this->assertSame('2026-11-25', $transient->data['costs']['rent_advance_to']);
        $this->assertSame('557.14', $transient->data['costs']['rent_advance']);
        $this->assertSame('1337.14', $transient->data['costs']['total_move_in']);
        $this->get(route('agreement.sign.document', $transient->signingCredential()))->assertOk()
            ->assertSee('confirmed accommodation period')->assertSee('25 November 2026')->assertSee('NZ$557.14');
        $whole = $this->generate($source, $data, 'whole_property');
        $this->assertSame('167.14', $whole->data['costs']['rent_advance']);
        $this->get(route('agreement.sign.document', $whole->signingCredential()))->assertOk()
            ->assertSee('Actual utility costs payable to Exalt separately')
            ->assertDontSee('NZ$460.00')->assertDontSee('Total Weekly Rent + Utilities');
    }

    public function test_revised_agreements_reject_invalid_utility_choices_and_require_a_whole_property_choice(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        $data['tenancy']['utility_option'] = ['1'];
        $this->postJson('/portal/accommodation/forms/agreements/preview', [
            'agreement_type' => 'standard_flatmate', 'data' => $data,
        ])->assertUnprocessable()->assertJsonValidationErrors('data.tenancy.utility_option');

        unset($data['tenancy']['utility_option']);
        $this->postJson('/portal/accommodation/forms/agreements/preview', [
            'agreement_type' => 'whole_property', 'data' => $data,
        ])->assertOk();
        $this->postJson('/portal/accommodation/forms/agreements/generate', [
            'source' => 'general', 'source_id' => $source->id, 'agreement_type' => 'whole_property', 'data' => $data,
        ])->assertUnprocessable()->assertJsonValidationErrors('data.tenancy.utility_option');
        $this->assertSame(0, AccommodationAgreement::count());
        Mail::assertNothingOutgoing();
    }

    public function test_preview_generate_and_signed_copy_share_canonical_terms(): void
    {
        [$staff, $alane, $property, $source, $data] = $this->setupAgreement();
        foreach (array_keys(AccommodationAgreement::TYPES) as $type) {
            $preview = $this->postJson('/portal/accommodation/forms/agreements/preview', ['agreement_type' => $type, 'data' => $data])->assertOk();
            $shortTerm = $type === 'transient_flatmate';
            $preview->assertJsonPath('data.costs.rent_advance_from', '2026-11-23')
                ->assertJsonPath('data.costs.rent_advance_to', $shortTerm ? '2026-12-17' : '2026-11-29')
                ->assertJsonPath('data.costs.prorated_days', 5)->assertJsonPath('data.costs.prorated_rent', '500.00')
                ->assertJsonPath('data.costs.total_move_in', $shortTerm ? '4400.00' : '2600.00')->assertJsonPath('data.tenancy.end_date', '2026-12-17');
            $preview->assertJsonPath('data.layout_version', AccommodationAgreement::LAYOUT_EXALT_2026_11);
            $this->assertStringNotContainsString('<script>text</script>', $preview->json('html'));
            $headings = ['>Terms &amp; Conditions</h2>', '>House Rules</h2>', '>Main Tenant [Exalt Property] Details</h3>',
                '>Sub-Tenant 1 Details</div>', '>Accommodation Information Declaration</h2>', '>Signatures</h2>', 'alt="Exalt Property Admin signature"'];
            $this->assertSameSectionOrder($preview->json('html'), $headings);
            $this->assertStringNotContainsString('<td>Signature:</td>', $preview->json('html'));
            $this->assertStringContainsString('<td>exaltinfo@luvep.com</td>', $preview->json('html'));
            $this->assertStringNotContainsString('Sub-Tenant 2', $preview->json('html'));
            $this->assertStringNotContainsString('exaltinfo@epathways.co.nz', $preview->json('html'));
            $this->assertStringContainsString(match ($type) {
                'standard_flatmate' => 'Standard Long-Term Payment Structure',
                'transient_flatmate' => 'ABSENCE DURING THE AGREED STAY',
                'whole_property' => 'Whole Property Tenancy Agreement',
            }, $preview->json('html'));
            $agreement = $this->generate($source, $data + ['layout_version' => 'legacy'], $type);
            $this->assertSame(AccommodationAgreement::LAYOUT_EXALT_2026_11, $agreement->data['layout_version']);
            $document = $this->get('/agreement/'.$agreement->signingCredential().'/document')->assertOk();
            $this->assertSameSectionOrder($document->getContent(), $headings);
            $this->assertSame($preview->json('data.costs'), $agreement->data['costs']);
            $this->assertSame($alane->id, $agreement->data['admin_user_id']);
            $this->assertSame(now('Pacific/Auckland')->toDateString(), $agreement->data['admin_signed_on']);
            $this->assertSame(AgreementTerms::SIGNATORY, $agreement->data['admin_name']);
            $this->assertNotSame($staff->id, $agreement->data['admin_user_id']);
            $this->assertStringStartsWith('%PDF-', Storage::disk('local')->get($agreement->pdf_path));
        }
        $this->fakeSignedPdf();
        $this->sign($agreement)->assertRedirect();
        $agreement->refresh();
        $tenant = Tenant::findOrFail($agreement->tenant_id);
        $this->assertSame('pending_payment', $tenant->current_status);
        $this->assertNull($tenant->bond_paid_nzd);
        $this->assertNull($tenant->advance_paid_nzd);
        $this->assertSame(0, $property->fresh()->rooms_occupied);
        $this->assertSame(0, Tenant::active()->count());
        $this->post('/portal/accommodation/tenants/'.$tenant->id.'/notice', ['reason' => 'Synthetic'])->assertUnprocessable();
        $this->assertSame('pending_payment', $tenant->fresh()->current_status);
        Mail::assertQueued(AccommodationSignedCopy::class, fn ($mail) => $mail->hasTo('tenant@example.test') && $mail->pdfPath === $agreement->signed_pdf_path);
        $copy = new AccommodationSignedCopy('Synthetic Tenant', $agreement->signed_pdf_path);
        $copy->assertSeeInHtml('Exalt Property Management');
        $copy->assertHasAttachmentFromStorageDisk('local', $agreement->signed_pdf_path, 'signed-exalt-agreement.pdf', ['mime' => 'application/pdf']);
        $this->get('/portal/accommodation/tenants/'.$tenant->id)->assertInertia(fn (Assert $p) => $p->has('signedAgreements', 1));
        $this->get('/portal/accommodation/tenants?search=Synthetic&status=pending_payment')->assertInertia(fn (Assert $p) => $p->has('tenants.data', 1));
        $this->get('/portal/accommodation/rent-utilities')->assertInertia(fn (Assert $p) => $p->has('groups', 0));
        $this->sign($agreement)->assertStatus(409);
        $this->assertSame(1, Tenant::count());
        Mail::assertQueued(AccommodationSignedCopy::class, 1);
        $this->post('/portal/accommodation/forms/agreements/'.$agreement->id.'/resend')->assertSessionHas('success');
        Mail::assertQueued(AccommodationSignedCopy::class, 2);
        $this->delete('/portal/accommodation/forms/agreements/'.$agreement->id)->assertSessionHas('error');
        $this->assertDatabaseHas('accommodation_agreements', ['id' => $agreement->id]);
        $this->delete('/portal/accommodation/properties/'.$property->id)->assertSessionHas('error');
        $this->get('/agreement/'.$agreement->signingCredential().'/signed-pdf')->assertDownload();
        $this->get('/agreement/not-a-real-token/signed-pdf')->assertNotFound();
    }

    public function test_completed_pdf_is_queued_separately_to_client_and_exalt_and_history_tracks_transport(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        config(['mail.accommodation_signed_copy_to' => 'exalt-test@example.test']);
        $this->fakeSignedPdf();
        $data['subtenants'][] = ['first_name' => 'Second', 'last_name' => 'Tenant', 'dob' => '1981-06-07', 'email' => 'second@example.test'];
        $agreement = $this->generate($source, $data);
        $link = Mail::queued(\App\Mail\AgreementSigningLink::class, fn ($mail) => $mail->hasTo('tenant@example.test'))->sole();
        $mailer = (new \Illuminate\Mail\MailManager(app()))->mailer('array');
        $link->send($mailer);
        $this->assertNotNull($agreement->emails()->whereKey($link->agreementEmailId)->sole()->sent_at);
        $this->get('/agreement/'.$agreement->signingCredential().'/sign')->assertOk();
        $this->sign($agreement)->assertRedirect();
        Mail::assertNotQueued(AccommodationSignedCopy::class);
        $this->post('/agreement/'.$agreement->signingCredential(1).'/sign', [
            'signer_name' => 'Second Tenant', 'signer_index' => 1, 'signature_data' => self::PNG, 'terms_accepted' => true,
        ])->assertRedirect();
        $this->assertSame('signed', $agreement->fresh()->status);
        Mail::assertQueued(AccommodationSignedCopy::class, 2);
        $client = Mail::queued(AccommodationSignedCopy::class, fn ($mail) => $mail->hasTo('tenant@example.test') && ! $mail->forExalt)->sole();
        $exalt = Mail::queued(AccommodationSignedCopy::class, fn ($mail) => $mail->hasTo('exalt-test@example.test') && $mail->forExalt)->sole();
        $this->assertSame($client->pdfPath, $exalt->pdfPath);
        $this->assertDatabaseHas('accommodation_agreement_emails', ['id' => $client->agreementEmailId, 'status' => 'queued', 'sent_at' => null]);
        $this->assertNotNull($client->send($mailer));
        $this->assertNull($client->send($mailer));
        $exalt->failed(new \RuntimeException('Synthetic mail failure'));
        $this->get('/portal/accommodation/forms/agreements/'.$agreement->id.'/history')->assertInertia(fn (Assert $page) => $page
            ->has('emails', 4)->where('emails.0.status', 'sent')->where('emails.2.kind', 'client_copy')
            ->where('emails.2.status', 'sent')->where('emails.3.status', 'failed')
            ->where('agreement.viewed', fn ($at) => filled($at))->where('agreement.signed', fn ($at) => filled($at)));
        $this->post('/portal/accommodation/forms/agreements/'.$agreement->id.'/email-exalt')->assertSessionHas('success');
        Mail::assertQueued(AccommodationSignedCopy::class, 3);
    }

    public function test_only_approved_signatory_can_append_legacy_countersignature_without_changing_original(): void
    {
        [$staff, $alane, $property, $source] = $this->setupAgreement();
        $original = \Barryvdh\DomPDF\Facade\Pdf::loadHTML('<p>Original client-signed terms</p>')->setPaper('a4')->output();
        Storage::disk('local')->put('signed/original.pdf', $original);
        $agreement = AccommodationAgreement::create([
            'agreement_type' => 'standard_flatmate', 'client_name' => 'Synthetic Tenant', 'property_address' => 'Test property',
            'pre_tenancy_form_id' => $source->id, 'property_id' => $property->id, 'status' => 'signed',
            'signing_token' => 'legacy-countersign-token', 'signed_at' => now(), 'signed_pdf_path' => 'signed/original.pdf', 'data' => ['costs' => ['total_move_in' => '42.00']],
        ]);
        $base = '/portal/accommodation/forms/agreements/'.$agreement->id;
        $valid = ['original_hash' => hash('sha256', $original), 'confirmed' => true];
        $this->actingAs($staff)->get($base.'/history')->assertInertia(fn (Assert $page) => $page
            ->where('reviewHash', null)->where('needsExaltSignature', true));
        $this->post($base.'/countersign', $valid)->assertForbidden();
        $this->actingAs($alane)->get($base.'/history')->assertInertia(fn (Assert $page) => $page->where('reviewHash', $valid['original_hash']));
        $this->post($base.'/countersign', ['original_hash' => str_repeat('0', 64), 'confirmed' => true])->assertInvalid('original_hash');
        $this->post($base.'/countersign', ['confirmed' => false] + $valid)->assertInvalid('confirmed');
        $this->post($base.'/countersign', $valid)->assertSessionHas('success');
        $agreement->refresh();
        $this->assertSame('signed/original.pdf', $agreement->signed_pdf_path);
        $this->assertSame('42.00', $agreement->data['costs']['total_move_in']);
        $this->assertSame($alane->id, $agreement->data['exalt_countersignature']['user_id']);
        $this->assertSame($original, Storage::disk('local')->get($agreement->signed_pdf_path));
        $copy = Storage::disk('local')->get($agreement->data['exalt_countersignature']['path']);
        $pdf = new \setasign\Fpdi\Fpdi;
        $this->assertSame(2, $pdf->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($copy)));
        $this->assertSame($original, $this->get('/agreement/legacy-countersign-token/signed-pdf')->streamedContent());
        $this->get($base.'/countersigned-pdf')->assertDownload();
        $this->post($base.'/countersign', $valid)->assertInvalid('original_hash');
        $this->actingAs(User::factory()->create(['role' => 'education', 'portal_access' => ['accommodation']]))
            ->get($base.'/countersigned-pdf')->assertForbidden();
        Mail::assertNothingQueued();
    }

    public function test_same_source_reuses_its_tenant_without_overwriting_identity_or_status(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        $this->fakeSignedPdf();
        $first = $this->generate($source, $data);
        $this->sign($first)->assertRedirect();
        $tenant = Tenant::findOrFail($first->fresh()->tenant_id);
        $tenant->update(['first_name' => 'Verified name', 'current_status' => 'active']);
        $second = $this->generate($source, $data);
        $this->sign($second)->assertRedirect();
        $this->assertSame($tenant->id, $second->fresh()->tenant_id);
        $this->assertSame('Verified name', $tenant->fresh()->first_name);
        $this->assertSame('active', $tenant->fresh()->current_status);
        $this->assertSame(1, Tenant::count());
    }

    public function test_failed_pdf_does_not_mark_signed_create_a_tenant_or_send_copy(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        $agreement = $this->generate($source, $data);
        $this->mock(PdfGenerator::class, fn ($m) => $m->shouldReceive('renderToFile')->andThrow(new \RuntimeException('Synthetic PDF failure')));
        $this->sign($agreement)->assertStatus(500);
        $this->assertSame('sent', $agreement->fresh()->status);
        $this->assertNull($agreement->fresh()->signed_pdf_path);
        $this->assertSame(0, Tenant::count());
        Mail::assertNotQueued(AccommodationSignedCopy::class);
    }

    public function test_missing_or_ambiguous_signatory_and_invalid_inputs_cannot_issue(): void
    {
        [, $alane, , $source, $data] = $this->setupAgreement();
        $alane->update(['signature_path' => null]);
        $this->post('/portal/accommodation/forms/agreements/generate', ['source' => 'general', 'source_id' => $source->id, 'agreement_type' => 'standard_flatmate', 'data' => $data])->assertSessionHasErrors('agreement');
        $this->assertSame(0, AccommodationAgreement::count());
        User::factory()->create(['role' => 'accommodation', 'name' => AgreementTerms::SIGNATORY, 'signature_path' => 'signatures/alane.png']);
        $this->assertNull(app(AgreementTerms::class)->signatory(), 'An unrelated same-name account must not substitute for the approved signer');
        $data['costs']['bond'] = '-1';
        $this->postJson('/portal/accommodation/forms/agreements/preview', ['agreement_type' => 'standard_flatmate', 'data' => $data])->assertUnprocessable()->assertJsonValidationErrors('data.costs.bond');
        $data['costs']['bond'] = '0';
        $data['tenancy']['move_in_date'] = '2027-01-01';
        $this->postJson('/portal/accommodation/forms/agreements/preview', ['agreement_type' => 'standard_flatmate', 'data' => $data])->assertUnprocessable()->assertJsonValidationErrors('data.tenancy.move_in_date');
    }

    public function test_signature_removed_after_lookup_cannot_issue_a_blank_agreement(): void
    {
        [, $alane, , $source, $data] = $this->setupAgreement();
        $this->partialMock(AgreementTerms::class, function ($mock) use ($alane) {
            $mock->shouldReceive('signatory')->andReturnUsing(function () use ($alane) {
                Storage::disk('local')->delete($alane->signature_path);

                return $alane;
            });
        });
        $this->post('/portal/accommodation/forms/agreements/generate', ['source' => 'general', 'source_id' => $source->id, 'agreement_type' => 'standard_flatmate', 'data' => $data])
            ->assertSessionHasErrors('agreement');
        $this->assertSame(0, AccommodationAgreement::count());
        Mail::assertNothingOutgoing();
    }

    public function test_monday_short_stay_month_end_and_dst_dates_have_explicit_results(): void
    {
        [, , , , $data] = $this->setupAgreement();
        $terms = app(AgreementTerms::class);
        $data['tenancy'] = ['commence_date' => '2026-09-28', 'move_in_date' => '2026-09-28', 'duration' => 1, 'duration_unit' => 'weeks', 'weekly_rent' => '700'];
        $calculated = $terms->calculate($data, true);
        $this->assertSame(0, $calculated['costs']['prorated_days']);
        $this->assertSame('2026-10-04', $calculated['tenancy']['end_date']);
        $this->assertSame('700.00', $calculated['costs']['rent_advance']);
        $data['tenancy'] = ['commence_date' => '2026-09-27', 'move_in_date' => '2026-09-27', 'duration' => 1, 'duration_unit' => 'days', 'weekly_rent' => '700'];
        $calculated = $terms->calculate($data, true);
        $this->assertSame(1, $calculated['costs']['prorated_days']);
        $this->assertSame('', $calculated['costs']['rent_advance_from']);
        $this->assertSame('100.00', $calculated['costs']['prorated_rent']);
        $data['tenancy'] = ['commence_date' => '2028-01-31', 'move_in_date' => '2028-01-31', 'duration' => 1, 'duration_unit' => 'months', 'weekly_rent' => '100.01'];
        $this->assertSame('2028-02-28', $terms->calculate($data, true)['tenancy']['end_date']);
        $data['tenancy'] = ['commence_date' => '2026-11-18', 'move_in_date' => '2026-11-18', 'duration' => 1, 'duration_unit' => 'months', 'weekly_rent' => '100.01'];
        $data['costs']['bond'] = '1.23';
        $data['costs']['deposit'] = '2.34';
        $calculated = $terms->calculate($data, true);
        $this->assertSame('71.44', $calculated['costs']['prorated_rent']);
        $this->assertSame('175.02', $calculated['costs']['total_move_in']);
    }

    public function test_onboarding_payment_activates_the_linked_tenant_without_duplicate(): void
    {
        [, , $property, , $data] = $this->setupAgreement();
        $data['tenancy']['duration'] = 1;
        $data['tenancy']['duration_unit'] = 'days';
        $source = EoiSubmission::create([
            'full_legal_name' => 'Synthetic Tenant', 'email' => 'onboarding@example.test', 'mobile' => '000',
            'id_number' => 'synthetic', 'visa_status' => 'Work Visa', 'nationality' => 'Synthetic',
            'preferred_name' => 'Synthetic', 'age' => 30, 'room_type_interest' => 'single',
            'tenancy_start_date' => '2026-11-18', 'stay_duration' => '1 month', 'occupants' => '1',
            'occupant_ages' => '30', 'employment_status' => 'Employed', 'current_address' => 'Synthetic',
            'current_address_duration' => '1 year', 'living_situation' => 'Renting', 'reason_for_moving' => 'Synthetic',
            'drinks_alcohol' => 'No', 'work_hours' => 'Day', 'flatmate_description' => 'Synthetic',
            'preferred_viewing_time' => 'Any', 'status' => 'pre_tenancy_form_completed',
            'pre_tenancy_form_data' => ['main' => ['full_legal_name' => 'Synthetic Tenant']], 'property_id' => $property->id,
        ]);
        $this->post('/portal/accommodation/forms/agreements/generate', ['source' => 'onboarding', 'source_id' => $source->id, 'agreement_type' => 'standard_flatmate', 'data' => $data])->assertSessionHasNoErrors();
        $agreement = AccommodationAgreement::latest('id')->firstOrFail();
        $this->fakeSignedPdf();
        $this->sign($agreement)->assertRedirect();
        $tenantId = $agreement->fresh()->tenant_id;
        $this->assertSame($tenantId, $source->fresh()->converted_to_tenant_id);
        $this->assertSame('agreement_signed', $source->fresh()->status);
        $payload = ['expected_tenant_version' => Tenant::findOrFail($tenantId)->move_in_version, 'property_id' => $property->id, 'first_name' => 'Synthetic', 'family_name' => 'Tenant', 'contract_type' => 'fixed_term', 'contract_start' => '2026-11-18', 'contract_end' => '2026-11-18'];
        $url = '/portal/accommodation/applications/'.$source->id;
        $this->post($url.'/convert', $payload)->assertSessionHas('error');
        $this->assertSame('pending_payment', Tenant::find($tenantId)->current_status);
        app(\App\Services\OnboardingTransitionService::class)->transition($source->fresh(), 'invoice_sent', ['invoice_amount_nzd' => 1500]);
        $this->patch($url.'/status', ['status' => 'payment_confirmed', 'verified_move_in_amount_nzd' => 1500])->assertSessionHasNoErrors();
        $roomId = (string) \Illuminate\Support\Str::uuid();
        $property->forceFill(['total_rooms' => 1, 'room_register' => [['id' => $roomId, 'name' => 'Room A', 'hold' => false]]])->save();
        $payload['assigned_room_ids'] = [$roomId];
        $this->post($url.'/convert', $payload)->assertRedirect('/portal/accommodation/tenants/'.$tenantId)->assertSessionHasNoErrors();
        $this->assertSame('active', Tenant::find($tenantId)->current_status);
        $this->assertSame([$roomId], Tenant::find($tenantId)->assigned_room_ids);
        $this->assertSame('moved_in', $source->fresh()->status);
        $this->assertSame(1, Tenant::count());
        $this->assertSame(1, $property->fresh()->rooms_occupied);
        $this->post($url.'/convert', $payload)->assertSessionHas('error');
        $this->assertSame(1, Tenant::count());
    }

    public function test_other_portal_users_cannot_read_or_issue_even_with_portal_grants(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        $agreement = $this->generate($source, $data);
        $user = User::factory()->create(['role' => 'education', 'portal_access' => ['accommodation']]);
        $this->actingAs($user)->get('/portal/accommodation/forms/agreements')->assertForbidden();
        $this->postJson('/portal/accommodation/forms/agreements/preview', ['agreement_type' => 'standard_flatmate', 'data' => $data])->assertForbidden();
        $this->get('/portal/accommodation/forms/agreements/'.$agreement->id.'/download')->assertForbidden();
        $this->post('/portal/accommodation/forms/agreements/generate', ['source' => 'general', 'source_id' => $source->id, 'agreement_type' => 'standard_flatmate', 'data' => $data])->assertForbidden();
        $this->assertSame(1, AccommodationAgreement::count());
    }

    public function test_legacy_issued_agreements_are_not_recalculated_or_auto_converted(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        $legacy = AccommodationAgreement::create([
            'agreement_type' => 'standard_flatmate', 'pre_tenancy_form_id' => $source->id,
            'client_name' => 'Legacy', 'data' => $data, 'signing_token' => 'legacy-token', 'status' => 'sent',
        ]);
        $legacyHeadings = ['>Sub-Tenant 1 Details</div>', '>Signatures</h2>', '>Terms &amp; Conditions</h2>', '>House Rules</h2>',
            '>Accommodation Information Declaration</h2>'];
        $this->get('/agreement/legacy-token/document')->assertOk()->assertSee('1.00')->assertSeeInOrder($legacyHeadings, false)
            ->assertSee('<td>Signature:</td>', false)->assertDontSee('Standard Long-Term Payment Structure', false);
        $this->mock(PdfGenerator::class, function ($mock) {
            $mock->shouldReceive('renderToFile')->andReturnUsing(function ($html, $path) {
                $this->assertSameSectionOrder($html, ['>Sub-Tenant 1 Details</div>', '>Signatures</h2>', '>Terms &amp; Conditions</h2>', '>House Rules</h2>']);
                Storage::disk('local')->put($path, '%PDF-legacy');

                return $path;
            });
        });
        $this->sign($legacy)->assertRedirect();
        $this->assertNull($legacy->fresh()->tenant_id);
        $this->assertSame('1.00', $legacy->fresh()->data['costs']['total_move_in']);
        $this->assertSame(0, Tenant::count());
        Mail::assertNotQueued(AccommodationSignedCopy::class);
    }

    public function test_actual_signed_pdf_preserves_notes_dates_and_signatory_snapshot(): void
    {
        [, $alane, , $source, $data] = $this->setupAgreement();
        $data['notes'] = "Synthetic special conditions for review.\nSecond line retained.";
        $agreement = $this->generate($source, $data);
        $snapshot = $agreement->data['admin_signature'];
        $alane->update(['signature_path' => null]);
        $this->post('/agreement/'.$agreement->signingCredential().'/sign', [
            'signer_name' => 'Synthetic Tenant', 'signature_data' => $snapshot, 'terms_accepted' => true,
        ])->assertRedirect();
        $agreement->refresh();
        $this->assertSame($snapshot, $agreement->data['admin_signature']);
        $bytes = Storage::disk('local')->get($agreement->signed_pdf_path);
        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertGreaterThan(5000, strlen($bytes));
        if ($qaDir = getenv('GJBKFO_QA_DIR')) {
            if (! is_dir($qaDir)) {
                mkdir($qaDir, 0777, true);
            }
            file_put_contents($qaDir.'/synthetic-signed-agreement.pdf', $bytes);
        }
    }

    public function test_each_listed_tenant_must_sign_before_completion(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        $invalid = $data;
        $invalid['subtenants'][] = ['first_name' => ''];
        $this->post('/portal/accommodation/forms/agreements/generate', [
            'source' => 'general', 'source_id' => $source->id, 'agreement_type' => 'standard_flatmate', 'data' => $invalid,
        ])->assertSessionHasErrors('data.subtenants.1.first_name');
        foreach (['Second', 'Third', 'Fourth', 'Fifth'] as $firstName) {
            $data['subtenants'][] = ['first_name' => $firstName, 'last_name' => 'Tenant', 'dob' => '1981-06-07', 'email' => strtolower($firstName).'@example.test'];
        }
        $data['tenant_signatures'] = [1 => ['name' => 'Forged evidence']];
        $agreement = $this->generate($source, $data);
        $this->assertSame([], $agreement->data['tenant_signatures']);
        $this->fakeSignedPdf();
        $this->sign($agreement)->assertRedirect('/agreement/'.$agreement->signingCredential().'/sign');
        $this->assertSame('viewed', $agreement->fresh()->status);
        $this->assertSame(0, Tenant::count());
        Mail::assertNotQueued(AccommodationSignedCopy::class);
        $this->sign($agreement)->assertStatus(409);
        $url = '/agreement/'.$agreement->signingCredential();
        $document = $this->get($url.'/document')->assertOk()->assertDontSee('Sub-Tenant 6');
        $this->assertSame(5, preg_match_all('/class="sign-cap">Sub-Tenant \d+ ·/', $document->getContent()));
        $this->assertSame(4, substr_count($document->getContent(), 'Awaiting signature'));
        foreach ([1 => 'Second', 2 => 'Third', 3 => 'Fourth', 4 => 'Fifth'] as $index => $firstName) {
            $document->assertSee('Sub-Tenant '.($index + 1).' Details');
            $url = '/agreement/'.$agreement->signingCredential($index);
            $this->post($url.'/sign', [
                'signer_name' => $firstName.' Tenant', 'signer_index' => $index,
                'signature_data' => self::PNG, 'terms_accepted' => true,
            ])->assertRedirect($url.($index === 4 ? '/signed' : '/sign'));
            if ($index < 4) {
                Mail::assertNotQueued(AccommodationSignedCopy::class);
            }
        }
        $this->assertSame('signed', $agreement->fresh()->status);
        $this->assertCount(5, $agreement->fresh()->data['tenant_signatures']);
        $this->assertSame(1, Tenant::count());
        Mail::assertQueued(AccommodationSignedCopy::class, 1);
    }

    public function test_revision_replaces_links_and_requires_both_adults_to_sign_again(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        $this->fakeSignedPdf();
        $data['subtenants'][] = ['first_name' => 'Adult', 'last_name' => 'Two', 'dob' => now('Pacific/Auckland')->subYearsNoOverflow(18)->toDateString(), 'email' => 'second@example.test'];
        $data['subtenants'][] = ['first_name' => 'Child', 'last_name' => 'One', 'dob' => now('Pacific/Auckland')->subYears(17)->toDateString(), 'email' => 'minor@example.test'];
        $data['subtenants'][] = ['first_name' => 'Child', 'last_name' => 'Two', 'dob' => '2018-05-05'];
        $agreement = $this->generate($source, $data);
        $root = '/portal/accommodation/forms/agreements/'.$agreement->id;
        $main = '/agreement/'.$agreement->signingCredential(0);
        $second = '/agreement/'.$agreement->signingCredential(1);
        $oldPdf = $agreement->pdf_path;
        $this->assertNull($agreement->signingCredential(2));
        $this->get('/agreement/'.$agreement->signing_token.'/sign')->assertNotFound();
        $doc = $this->get($main.'/document')->assertOk()->assertSee('Sub-Tenant 4 Details');
        $this->assertSame(2, substr_count($doc->getContent(), 'Awaiting signature'));
        $this->get($second.'/sign')->assertInertia(fn (Assert $page) => $page
            ->where('individualLink', true)->has('signers', 1)->where('signers.0.name', 'Adult Two'));
        $linkMail = \App\Mail\AgreementSigningLink::class;
        Mail::assertQueued($linkMail, 2);
        Mail::assertQueued(\App\Mail\AccommodationSigningNotice::class, 1);
        Mail::assertQueued(\App\Mail\AccommodationSigningNotice::class, fn ($mail) =>
            $mail->hasTo('janille@janilles.me') && $mail->agreementId === $agreement->id);
        Mail::assertQueued($linkMail, fn ($mail) => $mail->hasTo('second@example.test') && str_ends_with($mail->signUrl, $second.'/sign'));
        Mail::assertQueued($linkMail, fn ($mail) => $mail->hasTo('tenant@example.test') && str_ends_with($mail->signUrl, $main.'/sign'));
        Mail::assertNotQueued($linkMail, fn ($mail) => $mail->hasTo('minor@example.test'));

        $signature = ['signature_data' => self::PNG, 'terms_accepted' => true];
        $this->post($main.'/sign', ['signer_index' => 1, 'signer_name' => 'Adult Two'] + $signature)->assertUnprocessable();
        $this->sign($agreement)->assertRedirect($main.'/sign');
        $this->get($main.'/sign')->assertInertia(fn (Assert $page) => $page->where('signers.0.signed', true));
        $this->getJson($root.'/edit')->assertOk()->assertJsonPath('version', 1)->assertJsonMissingPath('data.tenant_signatures');
        $data['notes'] = 'Revised special conditions';
        $this->postJson('/portal/accommodation/forms/agreements/preview', [
            'agreement_type' => 'standard_flatmate', 'revision_id' => $agreement->id, 'data' => $data,
        ])->assertOk()->assertSee('Revised special conditions');
        $this->get($main.'/document')->assertOk()->assertDontSee('Revised special conditions');

        $this->post($root.'/revise', ['version' => 1, 'data' => $data])->assertSessionHas('success');
        $agreement->refresh();
        $this->assertSame(1, AccommodationAgreement::count());
        $this->assertSame('sent', $agreement->status);
        $this->assertSame([], $agreement->data['tenant_signatures']);
        Storage::disk('local')->assertExists([$oldPdf, $agreement->pdf_path]);
        $this->assertNotSame($oldPdf, $agreement->pdf_path);
        Mail::assertQueued($linkMail, 4);
        $this->get($root.'/history')->assertInertia(fn (Assert $page) => $page
            ->has('revisions', 1)->where('revisions.0.version', 1)->where('revisions.0.signers.0.signed', true)
            ->where('signers.0.signed', false)->where('signers.1.signed', false)->missing('revisions.0.data'));
        $this->get($root.'/history/1/pdf')->assertDownload('agreement-'.$agreement->id.'-version-1.pdf');
        $this->delete($root)->assertSessionHas('error');
        $this->post($root.'/revise', ['version' => 1, 'data' => $data])->assertSessionHasErrors('agreement');
        foreach ([$main, $second] as $old) {
            $this->get($old.'/sign')->assertNotFound();
            $this->get($old.'/document')->assertNotFound();
            $this->get($old.'/signed-pdf')->assertNotFound();
            $this->post($old.'/sign', ['signer_name' => 'Synthetic Tenant'] + $signature)->assertNotFound();
        }

        $revisedSecond = '/agreement/'.$agreement->signingCredential(1);
        $this->get($revisedSecond.'/document')->assertOk()->assertSee('Revised special conditions');
        $this->post($revisedSecond.'/sign', ['signer_name' => 'Adult Two'] + $signature)->assertRedirect($revisedSecond.'/sign');
        $this->assertSame(0, Tenant::count());
        $this->post($root.'/resend')->assertSessionHas('success');
        Mail::assertQueued($linkMail, 5);
        $this->sign($agreement)->assertRedirect('/agreement/'.$agreement->signingCredential(0).'/signed');
        $this->assertSame('signed', $agreement->fresh()->status);
        $this->assertSame(1, Tenant::count());
        $this->get($revisedSecond.'/signed-pdf')->assertDownload();
        $this->getJson($root.'/edit')->assertStatus(409);
    }

    public function test_existing_viewed_agreement_revises_from_the_saved_record(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        $data['subtenants'][] = ['first_name' => 'Second', 'last_name' => 'Tenant', 'dob' => '1981-06-07', 'email' => 'second@example.test'];
        $agreement = $this->generate($source, $data);
        $legacy = $agreement->data;
        unset($legacy['signer_indexes']);
        $agreement->update(['data' => $legacy, 'signing_token' => 'legacy-shared-link', 'status' => 'viewed']);
        $root = '/portal/accommodation/forms/agreements/'.$agreement->id;
        $this->get('/agreement/legacy-shared-link/sign')->assertInertia(fn (Assert $page) => $page->has('signers', 2));
        $edit = $this->getJson($root.'/edit')->assertOk()->assertJsonPath('data.subtenants.1.email', 'second@example.test');
        $this->post($root.'/revise', ['version' => $edit->json('version'), 'data' => $edit->json('data')])->assertSessionHas('success');
        $this->get('/agreement/legacy-shared-link/sign')->assertNotFound();
        $this->get($agreement->fresh()->signingUrl(1))->assertInertia(fn (Assert $page) => $page
            ->has('signers', 1)->where('signers.0.name', 'Second Tenant'));
        $this->assertSame(1, AccommodationAgreement::count());
    }

    public function test_resend_recovers_an_older_active_agreement_and_skips_outdated_queued_links(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        config(['app.url' => 'https://agreements.example.test']);
        $data['subtenants'][] = ['first_name' => 'Adult', 'last_name' => 'Two', 'dob' => '1990-01-01', 'email' => 'second@example.test'];
        $data['subtenants'][] = ['first_name' => 'Minor', 'last_name' => 'One', 'dob' => now('Pacific/Auckland')->subYears(17)->toDateString(), 'email' => 'minor@example.test'];
        $agreement = $this->generate($source, $data);
        $mailType = \App\Mail\AgreementSigningLink::class;
        $old = Mail::queued($mailType, fn ($mail) => $mail->hasTo('tenant@example.test'))->sole();
        $this->assertSame('agreements.example.test', parse_url($old->signUrl, PHP_URL_HOST));

        $agreement->forceFill(['signing_token' => null, 'created_at' => now()->subMonths(2)])->save();
        $mailer = (new \Illuminate\Mail\MailManager(app()))->mailer('array');
        $this->assertNull($old->send($mailer));
        $this->assertDatabaseHas('accommodation_agreement_emails', ['id' => $old->agreementEmailId, 'status' => 'superseded']);
        $this->get($old->signUrl)->assertNotFound()->assertSee('This signing link is unavailable')->assertHeader('Referrer-Policy', 'no-referrer');

        $this->post('/portal/accommodation/forms/agreements/'.$agreement->id.'/resend')->assertSessionHas('success');
        $agreement->refresh();
        $this->assertSame([0, 1], $agreement->data['signer_indexes']);
        $this->assertNotNull($agreement->signing_token);
        $this->assertNotSame($old->signUrl, $agreement->signingUrl(0));
        $current = Mail::queued($mailType, fn ($mail) => $mail->signUrl === $agreement->signingUrl(1))->sole();
        $this->assertNotNull($current->send($mailer));
        $this->assertNotNull($agreement->emails()->findOrFail($current->agreementEmailId)->transport_message_id);
        $this->get($current->signUrl)->assertInertia(fn (Assert $page) => $page
            ->where('individualLink', true)->has('signers', 1)->where('signers.0.name', 'Adult Two'));
        Mail::assertNotQueued($mailType, fn ($mail) => $mail->hasTo('minor@example.test'));
    }

    public function test_legacy_shared_link_can_be_resent_without_reissuing_the_agreement(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        $agreement = $this->generate($source, $data);
        $legacy = $agreement->data;
        unset($legacy['signer_indexes']);
        $agreement->update(['data' => $legacy, 'signing_token' => 'current-legacy-shared-link']);
        $this->post('/portal/accommodation/forms/agreements/'.$agreement->id.'/resend')->assertSessionHas('success');

        $mail = Mail::queued(\App\Mail\AgreementSigningLink::class, fn ($mail) => $mail->signUrl === $agreement->signingUrl())->sole();
        $this->assertNotNull($mail->send((new \Illuminate\Mail\MailManager(app()))->mailer('array')));
        $this->get($mail->signUrl)->assertInertia(fn (Assert $page) => $page->where('individualLink', false)->has('signers', 1));
        $this->assertSame('current-legacy-shared-link', $agreement->fresh()->signing_token);
        $this->assertSame(1, AccommodationAgreement::count());
    }

    public function test_exhausted_provider_credits_are_reported_on_new_send_and_resend(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        $user = 'smtp-synthetic@example.test';
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp-relay.brevo.com',
            'mail.mailers.smtp.username' => $user,
            'services.brevo.sms_key' => 'synthetic-key',
        ]);
        \Illuminate\Support\Facades\Http::fake(['https://api.brevo.com/v3/account' => \Illuminate\Support\Facades\Http::response([
            'relay' => ['data' => ['userName' => $user]],
            'plan' => [['type' => 'free', 'creditsType' => 'sendLimit', 'credits' => 0]],
        ])]);

        $this->post('/portal/accommodation/forms/agreements/generate', [
            'source' => 'general', 'source_id' => $source->id, 'agreement_type' => 'standard_flatmate', 'data' => $data,
        ])->assertSessionHas('error', fn ($error) => str_contains($error, 'no email credits'));
        $agreement = AccommodationAgreement::sole();
        $this->post('/portal/accommodation/forms/agreements/'.$agreement->id.'/resend')
            ->assertSessionHas('error', fn ($error) => str_contains($error, 'no email credits'));
        Mail::assertNotQueued(\App\Mail\AgreementSigningLink::class);
        $this->assertSame(0, $agreement->emails()->count());
        \Illuminate\Support\Facades\Http::assertSentCount(1);
    }

    public function test_family_cannot_issue_with_an_unknown_age_or_shared_adult_address(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        $data['subtenants'][] = ['first_name' => 'Second', 'email' => 'TENANT@example.test'];
        $url = '/portal/accommodation/forms/agreements/generate';
        $input = ['source' => 'general', 'source_id' => $source->id, 'agreement_type' => 'standard_flatmate'];
        $this->postJson($url, $input + ['data' => $data])->assertJsonValidationErrors('data.subtenants.1.dob');
        $data['subtenants'][1]['dob'] = '1990-05-05';
        $this->postJson($url, $input + ['data' => $data])->assertJsonValidationErrors('data.subtenants.1.email');
        $this->assertSame(0, AccommodationAgreement::count());
        Mail::assertNothingOutgoing();
    }

    public function test_transient_inclusive_rent_does_not_add_separate_utilities(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        $data['tenancy']['utility_option'] = '1';
        $data['tenancy']['utility_amount'] = '70';
        $agreement = $this->generate($source, $data, 'transient_flatmate');
        $this->fakeSignedPdf();
        $this->sign($agreement)->assertRedirect();
        $tenant = Tenant::findOrFail($agreement->fresh()->tenant_id);
        $this->assertSame('700.00', $tenant->weekly_total_due);
        $this->assertNull($tenant->weekly_utilities_nzd);
    }

    public function test_partial_signatures_and_freshly_completed_agreements_cannot_be_deleted(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        $data['subtenants'][] = ['first_name' => 'Second', 'last_name' => 'Tenant', 'dob' => '1981-06-07', 'email' => 'second@example.test'];
        $agreement = $this->generate($source, $data);
        $stale = $agreement->fresh();
        $this->sign($agreement)->assertRedirect();
        $url = '/portal/accommodation/forms/agreements/'.$agreement->id;
        $this->delete($url)->assertSessionHas('error');
        $this->assertCount(1, $agreement->fresh()->data['tenant_signatures']);
        Storage::disk('local')->assertExists($agreement->pdf_path);
        $this->fakeSignedPdf();
        $this->post('/agreement/'.$agreement->signingCredential(1).'/sign', ['signer_name' => 'Second Tenant', 'signer_index' => 1, 'signature_data' => self::PNG, 'terms_accepted' => true])->assertRedirect();
        // Route binding may have happened before the signature committed.
        app(\App\Http\Controllers\Portal\AccommodationAgreementController::class)->destroy($stale);
        $this->assertNotNull($agreement->fresh());
        Storage::disk('local')->assertExists($agreement->pdf_path);
        Storage::disk('local')->assertExists($agreement->fresh()->signed_pdf_path);
    }

    public function test_standalone_payment_review_activates_once_and_generic_edits_cannot_activate(): void
    {
        [, , $property, $source, $data] = $this->setupAgreement();
        $agreement = $this->generate($source, $data);
        $this->fakeSignedPdf();
        $this->sign($agreement)->assertRedirect();
        $tenant = Tenant::findOrFail($agreement->fresh()->tenant_id);
        $url = '/portal/accommodation/tenants/'.$tenant->id;
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('canActivate', true));
        $this->put($url, ['property_id' => $property->id, 'first_name' => 'Synthetic', 'family_name' => 'Tenant', 'contract_type' => 'fixed_term', 'current_status' => 'active'])->assertSessionHasErrors('current_status');
        $this->post($url.'/activate', [])->assertSessionHasErrors('payment_confirmed');
        $this->assertSame(0, $property->fresh()->rooms_occupied);
        $this->post($url.'/activate', ['payment_confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('active', $tenant->fresh()->current_status);
        $this->assertSame(1, $property->fresh()->rooms_occupied);
        $this->post($url.'/activate', ['payment_confirmed' => true])->assertStatus(422);
        $this->assertSame(1, Tenant::count());
    }

    public function test_conversion_reloads_stale_source_link_before_creating_a_tenant(): void
    {
        [, , $property, , $data] = $this->setupAgreement();
        $source = $this->onboardingSource($property);
        $this->post('/portal/accommodation/forms/agreements/generate', ['source' => 'onboarding', 'source_id' => $source->id, 'agreement_type' => 'standard_flatmate', 'data' => $data])->assertSessionHasNoErrors();
        $agreement = AccommodationAgreement::latest('id')->firstOrFail();
        $source->update(['status' => 'payment_confirmed']);
        $stale = $source->fresh();
        $this->fakeSignedPdf();
        $this->sign($agreement)->assertRedirect();
        $tenantId = $agreement->fresh()->tenant_id;
        $source->refresh()->update(['status' => 'payment_confirmed']);
        $request = \Mockery::mock(\App\Http\Requests\Onboarding\ConvertToTenantRequest::class);
        $request->shouldReceive('validated')->andReturn(['expected_tenant_version' => Tenant::findOrFail($tenantId)->move_in_version, 'property_id' => $property->id, 'first_name' => 'Synthetic', 'family_name' => 'Tenant', 'contract_type' => 'fixed_term', 'contract_start' => '2026-11-18', 'contract_end' => '2026-12-17']);
        app(\App\Http\Controllers\Portal\EoiSubmissionController::class)->convertToTenant($request, $stale);
        $this->assertSame(1, Tenant::count());
        $this->assertSame($tenantId, $source->fresh()->converted_to_tenant_id);
        $this->assertSame('active', Tenant::findOrFail($tenantId)->current_status);
    }

    public function test_onboarding_tenant_cannot_use_standalone_activation_or_expose_signing_link_to_other_roles(): void
    {
        [, , $property, , $data] = $this->setupAgreement();
        $source = $this->onboardingSource($property);
        $this->post('/portal/accommodation/forms/agreements/generate', ['source' => 'onboarding', 'source_id' => $source->id, 'agreement_type' => 'standard_flatmate', 'data' => $data])->assertSessionHasNoErrors();
        $agreement = AccommodationAgreement::latest('id')->firstOrFail();
        $this->fakeSignedPdf();
        $this->sign($agreement)->assertRedirect();
        $tenantId = $agreement->fresh()->tenant_id;
        $this->get('/portal/accommodation/tenants/'.$tenantId)->assertInertia(fn (Assert $page) => $page->where('canActivate', false));
        $this->post('/portal/accommodation/tenants/'.$tenantId.'/activate', ['payment_confirmed' => true])->assertStatus(422);
        $this->assertSame('pending_payment', Tenant::findOrFail($tenantId)->current_status);
        $this->actingAs(User::factory()->create(['role' => 'education', 'portal_access' => ['accommodation']]))
            ->get('/portal/accommodation/applications/'.$source->id)->assertInertia(fn (Assert $page) => $page->where('agreement', null));
    }

    public function test_signer_name_must_match_the_selected_party_and_pending_lifecycle_is_protected(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        $agreement = $this->generate($source, $data);
        $this->post('/agreement/'.$agreement->signingCredential().'/sign', ['signer_name' => 'Different Person', 'signature_data' => self::PNG, 'terms_accepted' => true])
            ->assertSessionHasErrors('signer_name');
        $this->assertSame([], $agreement->fresh()->data['tenant_signatures']);
        $this->fakeSignedPdf();
        $this->sign($agreement)->assertRedirect();
        $url = '/portal/accommodation/tenants/'.$agreement->fresh()->tenant_id;
        $this->post($url.'/vacate', ['vacate_date' => '2026-11-20'])->assertStatus(422);
        $this->post($url.'/renew', ['new_contract_start' => '2026-12-18', 'new_contract_end' => '2027-12-17'])->assertStatus(422);
        $this->actingAs(User::factory()->create(['role' => 'education', 'portal_access' => ['accommodation']]))
            ->post($url.'/activate', ['payment_confirmed' => true])->assertForbidden();
    }

    public function test_stale_move_in_form_cannot_erase_newly_recorded_payments_or_contacts(): void
    {
        [, , $property, , $data] = $this->setupAgreement();
        $source = $this->onboardingSource($property);
        $this->post('/portal/accommodation/forms/agreements/generate', ['source' => 'onboarding', 'source_id' => $source->id, 'agreement_type' => 'standard_flatmate', 'data' => $data])->assertSessionHasNoErrors();
        $agreement = AccommodationAgreement::latest('id')->firstOrFail();
        $this->fakeSignedPdf();
        $this->sign($agreement)->assertRedirect();
        $tenant = Tenant::findOrFail($agreement->fresh()->tenant_id);
        $payload = ['expected_tenant_version' => $tenant->move_in_version, 'property_id' => $property->id,
            'first_name' => 'Synthetic', 'family_name' => 'Tenant', 'contract_type' => 'fixed_term',
            'contract_start' => '2026-11-18', 'contract_end' => '2026-12-17', 'bond_paid_nzd' => '',
            'advance_paid_nzd' => '', 'email' => $tenant->email];
        $source->refresh()->update(['status' => 'payment_confirmed']);
        $tenant->update(['bond_paid_nzd' => 700, 'advance_paid_nzd' => 350, 'email' => 'corrected@example.test']);
        $url = '/portal/accommodation/applications/'.$source->id.'/convert';
        $this->post($url, $payload)->assertSessionHasErrors('expected_tenant_version');
        $tenant->refresh();
        $this->assertSame('700.00', $tenant->bond_paid_nzd);
        $this->assertSame('350.00', $tenant->advance_paid_nzd);
        $this->assertSame('corrected@example.test', $tenant->email);
        $this->assertSame('pending_payment', $tenant->current_status);
        $this->post($url, [...$payload, 'expected_tenant_version' => $tenant->move_in_version,
            'bond_paid_nzd' => $tenant->bond_paid_nzd, 'advance_paid_nzd' => $tenant->advance_paid_nzd,
            'email' => $tenant->email])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('active', $tenant->fresh()->current_status);
        $this->assertSame('700.00', $tenant->fresh()->bond_paid_nzd);
    }

    private function onboardingSource(Property $property): EoiSubmission
    {
        return EoiSubmission::create([
            'full_legal_name' => 'Synthetic Tenant', 'email' => 'onboarding@example.test', 'mobile' => '000',
            'id_number' => 'synthetic', 'visa_status' => 'Work Visa', 'nationality' => 'Synthetic',
            'preferred_name' => 'Synthetic', 'age' => 30, 'room_type_interest' => 'single',
            'tenancy_start_date' => '2026-11-18', 'stay_duration' => '1 month', 'occupants' => '1',
            'occupant_ages' => '30', 'employment_status' => 'Employed', 'current_address' => 'Synthetic',
            'current_address_duration' => '1 year', 'living_situation' => 'Renting', 'reason_for_moving' => 'Synthetic',
            'drinks_alcohol' => 'No', 'work_hours' => 'Day', 'flatmate_description' => 'Synthetic',
            'preferred_viewing_time' => 'Any', 'status' => 'pre_tenancy_form_completed',
            'pre_tenancy_form_data' => ['main' => ['full_legal_name' => 'Synthetic Tenant']], 'property_id' => $property->id,
        ]);
    }

    public function test_conflicting_link_rolls_back_the_last_signature_and_removes_its_pdf(): void
    {
        [, , , $source, $data] = $this->setupAgreement();
        $this->fakeSignedPdf();
        $first = $this->generate($source, $data);
        $this->sign($first)->assertRedirect();
        $data['property_id'] = Property::create(['name' => 'Different synthetic property', 'is_active' => true])->id;
        $second = $this->generate($source, $data);
        $files = Storage::disk('local')->allFiles();
        $this->sign($second)->assertUnprocessable();
        $this->assertSame('sent', $second->fresh()->status);
        $this->assertNull($second->fresh()->tenant_id);
        $this->assertSame([], $second->fresh()->data['tenant_signatures']);
        $this->assertSame($files, Storage::disk('local')->allFiles());
        $this->assertSame(1, Tenant::count());
        Mail::assertQueued(AccommodationSignedCopy::class, 1);
    }
}
