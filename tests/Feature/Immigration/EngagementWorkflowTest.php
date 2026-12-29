<?php

namespace Tests\Feature\Immigration;

use App\Models\FinanceReceivable;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use App\Models\VisaType;
use App\Services\Immigration\EngagementDocumentGenerator;
use App\Services\Immigration\InvoiceGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class EngagementWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private User $adviser;

    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $this->staff = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->adviser = User::factory()->create([
            'name' => 'Test Adviser', 'role' => User::ROLE_IMMIGRATION_ADVISER,
            'iaa_licence_number' => 'TEST12345', 'iaa_licence_expiry' => now()->addYear(),
        ]);
        $this->lead = Lead::create([
            'first_name' => 'Fixture', 'middle_name' => 'Middle', 'last_name' => 'Client',
            'email' => 'fixture@example.test', 'phone' => '+6495550100',
            'dob' => '1990-02-03', 'passport_number' => 'FIXTURE123',
            'residence_address_line_1' => '10 Sample Street', 'residence_city' => 'Auckland',
            'is_immigration_case' => true,
        ]);
        $this->actingAs($this->staff);
    }

    private function settings(string $type = 'initial_consultation'): array
    {
        return [
            'engagement_type' => $type, 'signer_id' => $this->adviser->id,
            'types' => [$type, 'invoice'], 'consultation_date' => '2026-11-02',
            'consultation_time' => '10:30', 'consultation_timezone' => 'Pacific/Auckland',
            'meeting_link' => 'https://meet.google.com/abc-defg-hij',
        ];
    }

    private function prepare(string $type = 'initial_consultation'): array
    {
        return $this->postJson("/admin/leads/{$this->lead->id}/engagement/prepare", $this->settings($type))
            ->assertOk()->json();
    }

    private function save(string $type = 'initial_consultation'): array
    {
        $prepared = $this->prepare($type);

        return $this->postJson("/admin/leads/{$this->lead->id}/engagement/save", ['token' => $prepared['token']])
            ->assertOk()->json();
    }

    public function test_generated_engagements_include_invoices_saved_before_revision_metadata(): void
    {
        $saved = $this->save();
        $invoice = $this->lead->documents()->where('source_variant', 'invoice')->sole();
        $notes = $invoice->notes;
        unset($notes['invoice_revision_of'], $notes['invoice_items']);
        $invoice->update(['notes' => $notes]);

        foreach (['', '?q=Fixture'] as $query) {
            $this->get('/portal/immigration/cases/engagement'.$query)->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->missing('loadError')
                    ->has('generated', 1)
                    ->where('generated.0.pack_id', $saved['pack_id'])
                    ->where('generated.0.total_amount', $notes['engagement_total'])
                    ->where('generated.0.has_invoice', true));
        }
    }

    public function test_sent_invoice_revision_keeps_agreement_and_emails_only_updated_invoice(): void
    {
        $base = "/admin/leads/{$this->lead->id}/engagement";
        $saved = $this->save();
        $firstReview = $this->postJson("$base/review", ['pack_id' => $saved['pack_id']])->assertOk()->json();
        $this->postJson("$base/send-reviewed", ['token' => $firstReview['token']])->assertOk();
        $original = $this->lead->documents()->where('source_variant', 'invoice')->sole();
        $agreement = $this->lead->documents()->where('source_variant', 'engagement:initial_consultation')->sole();
        $agreement->update(['client_signed_at' => now(), 'client_signer_name' => 'Fixture Client']);
        $agreementBefore = $agreement->getAttributes();
        $before = Storage::disk('local')->get($original->file_path);
        $ledger = $original->receivable()->sole();
        $url = "$base/invoices/{$original->id}/revision";

        $source = $this->getJson($url)->assertOk()->assertJsonPath('number', $original->invoice_number)->json();
        $items = $source['items'];
        $items[0]['unit_price'] = '345.00';
        $items[0]['includes_gst'] = true;
        $preview = $this->postJson($url, compact('items'))->assertOk()->assertJsonPath('total', 345)->json();
        $pdf = $this->get($preview['documents'][0]['preview_url'])->assertOk()->getContent();
        $text = (new Parser)->parseContent($pdf)->getText();
        $this->assertStringContainsString('345.00', $text);
        $this->assertStringContainsString('45.00', $text);
        $this->assertStringContainsString('Replaces invoice '.$original->invoice_number, $text);

        $this->postJson("$base/save", ['token' => $preview['token']])->assertOk();
        $draft = $this->getJson($url)->assertOk()->assertJsonPath('items.0.unit_price', '345.00')->json();
        $this->postJson($url, compact('items'))->assertUnprocessable();
        Mail::assertSentCount(1);
        $this->assertSame($ledger->invoice_no, $ledger->fresh()->invoice_no);
        $review = $this->postJson("$base/review", ['pack_id' => $draft['pack_id']])->assertOk()
            ->assertJsonCount(1, 'documents')->assertJsonPath('documents.0.type', 'invoice')->json();
        $this->assertStringNotContainsString('Open and sign your agreement', $review['html']);
        $this->postJson("$base/send-reviewed", ['token' => $review['token']])->assertOk()
            ->assertJsonPath('message', 'Revised invoice emailed to the client.');
        $this->postJson("$base/send-reviewed", ['token' => $review['token']])->assertUnprocessable();

        Mail::assertSentCount(2);
        Mail::assertSent(\App\Mail\ReviewedEngagementMail::class, fn ($mail) =>
            $mail->hasTo($this->lead->email)
            && count($mail->files) === 1
            && $mail->files[0]['type'] === 'invoice'
            && base64_decode($mail->files[0]['bytes']) === $pdf);
        $issued = LeadDocument::findOrFail($draft['draft_id']);
        $this->assertSame($agreementBefore, $agreement->fresh()->getAttributes());
        $this->assertSame($before, Storage::disk('local')->get($original->file_path));
        $this->assertSame($issued->id, $original->fresh()->notes['invoice_replaced_by']);
        $this->assertSame($ledger->id, $issued->receivable()->sole()->id);
        $this->assertSame('345.00', $ledger->fresh()->amount);
        $this->assertSame($original->invoice_number, $ledger->invoiceReplacements()->sole()->previous_number);
    }

    public function test_removing_one_issued_invoice_voids_only_its_own_finance_entry(): void
    {
        $base = "/admin/leads/{$this->lead->id}/engagement";
        foreach (range(1, 2) as $index) {
            $saved = $this->save();
            $review = $this->postJson("$base/review", ['pack_id' => $saved['pack_id']])->assertOk()->json();
            $this->postJson("$base/send-reviewed", ['token' => $review['token']])->assertOk();
        }
        [$invoice, $other] = $this->lead->documents()->where('source_variant', 'invoice')->orderBy('id')->get()->all();
        $target = "/admin/leads/{$this->lead->id}/invoice/documents/{$invoice->id}";
        $other->receivable()->update(['status' => 'paid']);
        $this->deleteJson("/admin/leads/{$this->lead->id}/invoice/documents/{$other->id}", ['invoice_number' => $other->invoice_number])
            ->assertUnprocessable()->assertJsonValidationErrors('invoice');
        $this->deleteJson($target, ['invoice_number' => 'INV-999999'])->assertUnprocessable();
        $this->deleteJson($target, ['invoice_number' => $invoice->invoice_number])->assertOk();

        $this->assertSame('void', $invoice->receivable()->sole()->status);
        $this->assertSame('paid', $other->receivable()->sole()->status);
        $this->assertSame($this->staff->id, $invoice->fresh()->notes['invoice_voided_from_immigration_by']);
        $this->assertNull($other->fresh()->notes['invoice_voided_from_immigration_at'] ?? null);
        Storage::disk('local')->assertExists($invoice->file_path);
        $this->assertFalse(\App\Services\PaymentProofService::invoiceQuery($this->lead)->whereKey($invoice->id)->exists());
        $this->get('/portal/finance/receivables?q='.$invoice->invoice_number)->assertInertia(fn (Assert $page) => $page->has('rows', 0));
        $this->get('/portal/finance/receivables?status=void&q='.$invoice->invoice_number)->assertInertia(fn (Assert $page) => $page
            ->has('rows', 1)->where('rows.0.payment_status', 'void')->where('rows.0.invoice_no', $invoice->invoice_number));
        $this->assertSame(2, $this->lead->documents()->where('source_variant', 'engagement:initial_consultation')->count());
    }

    public function test_explicit_usd_consultation_currency_is_preserved_in_previews_draft_and_signing(): void
    {
        $base = "/admin/leads/{$this->lead->id}";
        $settings = array_replace($this->settings(), [
            'consultation_mode' => 'face_to_face', 'consultation_address' => '20 Example Road, Auckland',
            'service_fee' => '300.00', 'service_currency' => 'USD', 'include_gst' => false,
        ]);
        $query = http_build_query($settings + ['signer' => $this->adviser->id]);
        foreach (['engage_initial_consultation', 'engage_invoice'] as $type) {
            $this->get("{$base}/generate/{$type}/preview?{$query}")->assertOk()->assertSee('USD')->assertDontSee('NZD');
        }
        $prepared = $this->postJson("{$base}/engagement/prepare", $settings)->assertOk()->assertJsonPath('currency', 'USD')->json();
        $saved = $this->postJson("{$base}/engagement/save", ['token' => $prepared['token']])->assertOk()->json();
        $docs = LeadDocument::where('notes->engagement_pack_id', $saved['pack_id'])->get();
        foreach ($docs as $doc) {
            $this->assertSame('USD', $doc->notes['engagement_currency']);
            $this->assertSame('USD', $doc->notes['engagement_settings']['service_currency']);
            $text = (new Parser)->parseContent(Storage::disk('local')->get($doc->file_path))->getText();
            $this->assertStringContainsString('USD', $text);
            $this->assertStringNotContainsString('NZD', $text);
            $this->assertStringContainsString('300.00', $text);
        }
        $agreement = $docs->firstWhere('source_variant', 'engagement:initial_consultation');
        $snapshot = $agreement->notes['engagement_payload'];
        $html = app(EngagementDocumentGenerator::class)->renderHtml($this->lead, 'initial_consultation', ['payload_snapshot' => $snapshot]);
        $this->assertStringContainsString('USD', $html);
        $this->assertStringNotContainsString('NZD', $html);
        foreach (['EUR', null, ['NZD']] as $invalid) {
            $this->postJson("{$base}/engagement/prepare", array_replace($settings, ['service_currency' => $invalid]))
                ->assertUnprocessable()->assertJsonValidationErrors('service_currency');
        }
        $this->assertSame('NZD', EngagementDocumentGenerator::servicePricing('oia', ['service_currency' => 'USD'])['currency']);
        Mail::assertNothingOutgoing();
        $review = $this->postJson("{$base}/engagement/review", ['pack_id' => $saved['pack_id']])->assertOk()->json();
        $this->postJson("{$base}/engagement/send-reviewed", ['token' => $review['token']])->assertOk();
        Mail::assertSent(\App\Mail\ReviewedEngagementMail::class, function ($mail) use ($review) {
            $this->assertSame($review['html'], $mail->htmlBody);
            foreach ($mail->files as $file) {
                $text = (new Parser)->parseContent(base64_decode($file['bytes']))->getText();
                $this->assertStringContainsString('USD', $text);
                $this->assertStringNotContainsString('NZD', $text);
                $this->assertStringContainsString('300.00', $text);
            }
            return $mail->hasTo('fixture@example.test');
        });
        $invoice = $docs->firstWhere('source_variant', 'invoice');
        $this->assertDatabaseHas('finance_receivables', [
            'invoice_document_id' => $invoice->id, 'currency' => 'USD', 'amount' => 300,
        ]);
        $signing = '/engagement/'.$agreement->notes['engagement_signing_token'].'/documents/'.$agreement->id;
        $this->post($signing.'/sign', [
            'signer_name' => 'Fixture Client',
            'signature_data' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull($agreement->fresh()->client_signed_at);
        $signedText = (new Parser)->parseContent(Storage::disk('local')->get($agreement->file_path))->getText();
        $this->assertStringContainsString('USD', $signedText);
        $this->assertStringNotContainsString('NZD', $signedText);
        $this->assertStringContainsString('300.00', $signedText);
    }

    public function test_consultation_sections_flow_without_a_blank_page_before_cancellation(): void
    {
        $this->lead->forceFill(['first_name' => 'Sample Arpankumar', 'middle_name' => null, 'last_name' => 'CLIENT'])->save();
        foreach (['online', 'face_to_face'] as $mode) {
            $settings = array_replace($this->settings(), [
                'consultation_mode' => $mode, 'service_fee' => '300.00',
                'consultation_address' => '4/15 Example Way, Albany, Auckland 0632',
            ]);
            $pdf = app(EngagementDocumentGenerator::class)->pdfBinary($this->lead, 'initial_consultation', $settings);
            $pages = (new Parser)->parseContent($pdf)->getPages();
            $this->assertCount(2, $pages, 'The consultation must not add a third page before section 5.');
            $lastPage = end($pages)->getText();
            $this->assertStringContainsString('4. Visa Processing', $lastPage);
            $this->assertStringContainsString('5. Cancellation', $lastPage);
            $this->assertStringContainsString('7. Acknowledgment', $lastPage);
        }
        Mail::assertNothingOutgoing();
    }

    public function test_consultation_requires_only_the_selected_arrangement(): void
    {
        $url = "/admin/leads/{$this->lead->id}/engagement/prepare";
        foreach ([null, 'online'] as $mode) {
            $settings = array_replace($this->settings(), ['meeting_link' => '', 'consultation_address' => 'Unused address']);
            if ($mode !== null) {
                $settings['consultation_mode'] = $mode;
            }
            $this->postJson($url, $settings)->assertUnprocessable()->assertJsonValidationErrors('meeting_link');
        }
        $face = array_replace($this->settings(), ['consultation_mode' => 'face_to_face', 'meeting_link' => 'invalid']);
        $this->postJson($url, $face)->assertUnprocessable()->assertJsonValidationErrors('consultation_address');
        $this->postJson($url, $face + ['consultation_address' => '   '])->assertUnprocessable()->assertJsonValidationErrors('consultation_address');
        $this->postJson($url, $face + ['consultation_address' => '20 Example Road, Auckland'])->assertOk();
        $this->postJson($url, array_replace($this->settings(), ['consultation_mode' => 'unknown']))
            ->assertUnprocessable()->assertJsonValidationErrors('consultation_mode');
        $this->postJson($url, array_replace($this->settings(), ['meeting_link' => 'http://meet.google.com/test']))
            ->assertUnprocessable()->assertJsonValidationErrors('meeting_link');
        $this->postJson($url, array_replace($this->settings(), ['meeting_link' => 'https://meet.google.com/'.str_repeat('x', 1000)]))
            ->assertUnprocessable()->assertJsonValidationErrors('meeting_link');
        $this->postJson($url, $face + ['consultation_address' => str_repeat('A', 2001)])
            ->assertUnprocessable()->assertJsonValidationErrors('consultation_address');
        foreach ([null, ['face_to_face']] as $invalidMode) {
            $this->postJson($url, array_replace($this->settings(), ['consultation_mode' => $invalidMode]))
                ->assertUnprocessable()->assertJsonValidationErrors('consultation_mode');
        }
        Mail::assertNothingOutgoing();
    }

    public function test_consultation_arrangement_survives_preview_save_email_and_signing(): void
    {
        $base = "/admin/leads/{$this->lead->id}";
        foreach (['online', 'face_to_face'] as $mode) {
            $online = $mode === 'online';
            $label = $online ? 'Online Consultation' : 'Face-to-Face Consultation';
            $detail = $online ? 'https://meet.google.com/abc-defg-hij' : '20 Example Road, Auckland';
            $settings = array_replace($this->settings(), [
                'consultation_mode' => $mode, 'consultation_address' => $online ? 'UNUSED ADDRESS' : $detail,
                'meeting_link' => $online ? $detail : 'https://meet.google.com/unused-link',
            ]);
            $query = http_build_query($settings + ['signer' => $this->adviser->id]);
            foreach (['engage_initial_consultation', 'engage_invoice'] as $type) {
                $this->get("{$base}/generate/{$type}/preview?{$query}")->assertOk()->assertSee($label)->assertSee($detail)
                    ->assertDontSee('UNUSED ADDRESS')->assertDontSee('unused-link');
            }
            $prepared = $this->postJson("{$base}/engagement/prepare", $settings)->assertOk()->json();
            $saved = $this->postJson("{$base}/engagement/save", ['token' => $prepared['token']])->assertOk()->json();
            $docs = LeadDocument::where('notes->engagement_pack_id', $saved['pack_id'])->get();
            foreach ($docs as $doc) {
                $this->assertSame($mode, $doc->notes['engagement_settings']['consultation_mode']);
                $this->assertArrayNotHasKey($online ? 'consultation_address' : 'meeting_link', $doc->notes['engagement_settings']);
                $text = (new Parser)->parseContent(Storage::disk('local')->get($doc->file_path))->getText();
                $this->assertStringContainsString($label, $text);
                $this->assertStringContainsString($detail, $text);
                $this->assertStringNotContainsString('unused-link', $text);
                $this->assertStringNotContainsString('UNUSED ADDRESS', $text);
            }
            $review = $this->postJson("{$base}/engagement/review", ['pack_id' => $saved['pack_id']])->assertOk()->json();
            $this->assertStringContainsString($label, $review['html']);
            $this->assertStringContainsString($detail, $review['html']);
            Mail::assertNothingOutgoing();
            $agreement = $docs->firstWhere('source_variant', 'engagement:initial_consultation');
            $this->postJson("{$base}/engagement/send-reviewed", ['token' => $review['token']])->assertOk();
            Mail::assertSent(\App\Mail\ReviewedEngagementMail::class, function ($mail) use ($review, $label, $detail, $online) {
                $this->assertSame($review['html'], $mail->htmlBody);
                $this->assertStringContainsString($label, $mail->htmlBody);
                $this->assertStringContainsString($detail, $mail->htmlBody);
                $this->assertStringNotContainsString($online ? 'UNUSED ADDRESS' : 'unused-link', $mail->htmlBody);
                return $mail->hasTo('fixture@example.test') && count($mail->files) === 2;
            });
            Mail::fake();
            $signing = '/engagement/'.$agreement->notes['engagement_signing_token'].'/documents/'.$agreement->id;
            $this->get($signing.'/preview')->assertOk()->assertSee($label)->assertSee($detail);
            $this->post($signing.'/sign', [
                'signer_name' => 'Fixture Client',
                'signature_data' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            ])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertNotNull($agreement->fresh()->client_signed_at);
            $text = (new Parser)->parseContent(Storage::disk('local')->get($agreement->file_path))->getText();
            $this->assertStringContainsString($label, $text);
            $this->assertStringContainsString($detail, $text);
            Mail::fake();
        }
    }

    public function test_custom_consultation_email_includes_escaped_arrangement_details(): void
    {
        $template = \App\Models\MessageTemplate::create([
            'key' => 'initial_consultation_agreement', 'name' => 'Consultation fixture', 'department' => '',
            'is_active' => true, 'channels' => ['email'], 'email_subject' => 'Consultation',
            'email_body' => '<p>Review your agreement.</p>',
        ]);
        $settings = array_replace($this->settings(), [
            'consultation_mode' => 'face_to_face', 'meeting_link' => '',
            'consultation_address' => '20 Example Road <script>alert(1)</script>',
        ]);
        $base = "/admin/leads/{$this->lead->id}/engagement";
        $prepared = $this->postJson($base.'/prepare', $settings)->assertOk()->json();
        $saved = $this->postJson($base.'/save', ['token' => $prepared['token']])->assertOk()->json();
        $review = $this->postJson($base.'/review', ['pack_id' => $saved['pack_id']])->assertOk()->json();
        $this->assertStringContainsString('Review your agreement.', $review['html']);
        $this->assertStringContainsString('Face-to-Face Consultation', $review['html']);
        $this->assertStringContainsString('&lt;script&gt;', $review['html']);
        $this->assertStringNotContainsString('<script>', $review['html']);
        foreach (['**Review your agreement.**', '<html><body><p>Review your agreement.</p></body></html>'] as $body) {
            $template->update(['email_body' => $body, 'design_json' => str_starts_with($body, '<html>') ? ['body' => []] : null]);
            $html = $this->postJson($base.'/review', ['pack_id' => $saved['pack_id']])->assertOk()->json('html');
            $this->assertStringContainsString('Face-to-Face Consultation', $html);
            $this->assertStringNotContainsString('**Review', $html);
            $this->assertLessThan(stripos($html, '</body>'), strpos($html, 'Face-to-Face Consultation'));
        }
        Mail::assertNothingOutgoing();
    }

    public function test_prepare_and_save_never_send_and_save_is_idempotent(): void
    {
        \App\Models\EmailAutomationMessage::create([
            'event_key' => 'immigration.invoice.sent', 'recipient' => 'client', 'template_key' => 'migration_agreement', 'enabled' => true,
        ]);
        \App\Models\EmailAutomationMessage::create([
            'event_key' => 'immigration.engagement.sent', 'recipient' => 'client', 'template_key' => 'migration_agreement', 'enabled' => true,
        ]);
        $p = $this->prepare();
        $this->assertDatabaseCount('lead_documents', 0);
        $this->assertSame('NZD', $p['currency']);
        $this->assertEquals(250, $p['total']);
        $this->get($p['documents'][0]['preview_url'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $a = $this->postJson("/admin/leads/{$this->lead->id}/engagement/save", ['token' => $p['token']])->assertOk()->json();
        $b = $this->postJson("/admin/leads/{$this->lead->id}/engagement/save", ['token' => $p['token']])->assertOk()->json();
        $this->assertSame($a['pack_id'], $b['pack_id']);
        $this->assertDatabaseCount('lead_documents', 2);
        $this->assertNull($this->lead->fresh()->engagement_sent_at);
        Mail::assertNothingOutgoing();
    }

    public function test_finance_lists_saved_draft_and_posts_only_after_the_reviewed_send(): void
    {
        $pack = $this->save();
        $doc = LeadDocument::whereNotNull('invoice_number')->sole();
        $url = '/portal/finance/receivables?q='.$doc->invoice_number;
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->has('rows', 1)->where('rows.0.invoice_no', $doc->invoice_number)
            ->where('rows.0.payment_status', 'draft')->where('summary.outstanding', 0));
        $this->assertDatabaseCount('finance_receivables', 0);
        $review = $this->postJson("/admin/leads/{$this->lead->id}/engagement/review", ['pack_id' => $pack['pack_id']])->assertOk()->json();
        $this->postJson("/admin/leads/{$this->lead->id}/engagement/send-reviewed", ['token' => $review['token']])->assertOk();

        $entry = FinanceReceivable::sole();
        $this->assertSame($doc->id, $entry->invoice_document_id);
        $this->assertSame($doc->invoice_number, $entry->invoice_no);
        $this->assertSame('NZD', $entry->currency);
        $this->assertSame('250.00', $entry->amount);
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->has('rows', 1)->where('rows.0.invoice_no', $doc->invoice_number)
            ->where('rows.0.payment_status', 'open'));
    }

    public function test_oia_and_consultation_are_separate_packs_with_correct_invoice_totals(): void
    {
        $a = $this->save();
        $b = $this->save('oia');
        $this->assertNotSame($a['pack_id'], $b['pack_id']);
        $this->assertSame('NZD', $b['currency']);
        $this->assertEquals(575, $b['total']);
        $this->assertDatabaseCount('lead_documents', 4);
        Mail::assertNothingOutgoing();
    }

    public function test_custom_service_fees_match_the_previews_invoice_and_issued_agreement(): void
    {
        $base = "/admin/leads/{$this->lead->id}";

        foreach ([['initial_consultation', 'NZD', '315.25', true, 362.54], ['oia', 'NZD', '620.10', false, 620.10]] as [$type, $currency, $fee, $includeGst, $total]) {
            $settings = $this->settings($type) + ['service_fee' => $fee, 'include_gst' => $includeGst];
            $query = http_build_query($settings + ['signer' => $this->adviser->id]);
            $this->get("{$base}/generate/engage_{$type}/preview?{$query}")->assertOk()->assertSee($fee);
            $this->get("{$base}/generate/engage_invoice/preview?{$query}")->assertOk()
                ->assertSee(number_format($total, 2))->assertSee($currency);

            $prepared = $this->postJson("{$base}/engagement/prepare", $settings)->assertOk()
                ->assertJsonPath('currency', $currency)->assertJsonPath('total', fn ($value) => (float) $value === $total)->json();
            $saved = $this->postJson("{$base}/engagement/save", ['token' => $prepared['token']])->assertOk()->json();
            $documents = LeadDocument::where('notes->engagement_pack_id', $saved['pack_id'])->get();
            $agreement = $documents->firstWhere('source_variant', 'engagement:'.$type);
            $invoice = $documents->firstWhere('source_variant', 'invoice');
            $this->assertEquals($total, $invoice->invoice_total);
            $this->assertEquals($fee, $agreement->notes['engagement_fee_excl']);
            $this->assertSame($fee, $agreement->notes['engagement_settings']['service_fee']);

            $review = $this->postJson("{$base}/engagement/review", ['pack_id' => $saved['pack_id']])->assertOk()->json();
            $this->postJson("{$base}/engagement/send-reviewed", ['token' => $review['token']])->assertOk();
            $token = $agreement->notes['engagement_signing_token'];
            $signingUrl = "/engagement/{$token}/documents/{$agreement->id}";
            $this->get($signingUrl.'/preview')->assertOk()->assertSee($fee);
            $this->post($signingUrl.'/sign', [
                'signer_name' => 'Fixture Client',
                'signature_data' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            ])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertNotNull($agreement->fresh()->client_signed_at);
            $signedPdf = Storage::disk('local')->get($agreement->file_path);
            $this->assertStringContainsString($fee, (new Parser)->parseContent($signedPdf)->getText());
            $this->assertDatabaseHas('finance_receivables', [
                'invoice_document_id' => $invoice->id, 'currency' => $currency, 'amount' => $total,
            ]);
        }
    }

    public function test_each_service_honours_gst_selection_in_preview_saved_pdf_and_reopened_draft(): void
    {
        $base = "/admin/leads/{$this->lead->id}";
        foreach (['initial_consultation' => 'NZD', 'oia' => 'NZD'] as $type => $currency) {
            foreach ([false, true] as $includeGst) {
                foreach (['0.00', '123.45'] as $fee) {
                    $gst = $includeGst ? round((float) $fee * 0.15, 2) : 0;
                    $total = round((float) $fee + $gst, 2);
                    $settings = $this->settings($type) + ['service_fee' => $fee, 'include_gst' => $includeGst];
                    $query = http_build_query($settings + ['signer' => $this->adviser->id]);
                    foreach (["engage_{$type}", 'engage_invoice'] as $document) {
                        $this->get("{$base}/generate/{$document}/preview?{$query}")->assertOk()
                            ->assertSee(number_format($total, 2))->assertSee($currency);
                    }
                    $prepared = $this->postJson("{$base}/engagement/prepare", $settings)->assertOk()
                        ->assertJsonPath('total', fn ($value) => (float) $value === $total)->json();
                    $saved = $this->postJson("{$base}/engagement/save", ['token' => $prepared['token']])->assertOk()->json();
                    $documents = LeadDocument::where('notes->engagement_pack_id', $saved['pack_id'])->get();
                    $agreement = $documents->firstWhere('source_variant', 'engagement:'.$type);
                    $invoice = $documents->firstWhere('source_variant', 'invoice');
                    $this->assertSame($includeGst, $agreement->notes['engagement_settings']['include_gst']);
                    $this->assertSame($fee, $agreement->notes['engagement_settings']['service_fee']);
                    $this->assertEquals($total, $invoice->invoice_total);
                    $this->assertEquals($gst, $agreement->notes['engagement_payload']['service_pricing']['gst']);
                    foreach ($documents as $document) {
                        $text = (new Parser)->parseContent(Storage::disk('local')->get($document->file_path))->getText();
                        $this->assertStringContainsString(number_format($total, 2), $text);
                        $this->assertStringContainsString($currency, $text);
                        if ($document->id === $invoice->id) {
                            $this->assertSame($includeGst, str_contains($text, 'GST (15%)'));
                        }
                    }
                    $this->get('/portal/immigration/cases/engagement')->assertOk()->assertInertia(fn ($page) => $page
                        ->where('generated.0.pack_id', $saved['pack_id'])
                        ->where('generated.0.include_gst', $includeGst)
                        ->where('generated.0.engagement_settings.service_fee', $fee));
                    $snapshot = $agreement->notes['engagement_payload'];
                    $this->lead->update(['first_name' => 'Changed']);
                    $html = app(EngagementDocumentGenerator::class)->renderHtml($this->lead, $type, array_merge($settings, [
                        'service_fee' => '999.00', 'include_gst' => ! $includeGst, 'payload_snapshot' => $snapshot,
                    ]));
                    $this->assertStringContainsString(number_format($total, 2), $html);
                    $this->assertStringNotContainsString('999.00', $html);
                }
            }
        }
        Mail::assertNothingOutgoing();
    }

    public function test_form_encoded_gst_flags_are_saved_and_reopened_as_booleans(): void
    {
        foreach (['initial_consultation', 'oia'] as $type) {
            foreach (['0' => false, '1' => true] as $flag => $expected) {
                $settings = $this->settings($type) + ['include_gst' => (string) $flag];
                $prepared = $this->post("/admin/leads/{$this->lead->id}/engagement/prepare", $settings, ['Accept' => 'application/json'])
                    ->assertOk()->json();
                $saved = $this->postJson("/admin/leads/{$this->lead->id}/engagement/save", ['token' => $prepared['token']])->assertOk()->json();
                $agreement = LeadDocument::where('notes->engagement_pack_id', $saved['pack_id'])->where('source_variant', 'engagement:'.$type)->sole();
                $this->assertSame($expected, $agreement->notes['engagement_settings']['include_gst']);
                $this->get('/portal/immigration/cases/engagement')->assertOk()->assertInertia(fn ($page) => $page
                    ->where('generated.0.include_gst', $expected)->where('generated.0.engagement_settings.include_gst', $expected));
            }
        }
        Mail::assertNothingOutgoing();
    }

    public function test_new_standalone_service_generation_freezes_its_fee_snapshot(): void
    {
        $generator = app(EngagementDocumentGenerator::class);
        foreach (['initial_consultation', 'oia'] as $type) {
            $document = $generator->generate($this->lead, $type, $this->settings($type) + ['service_fee' => '123.45', 'include_gst' => false]);
            $this->assertEquals(123.45, $document->notes['engagement_payload']['service_pricing']['grand_total']);
            $html = $generator->renderHtml($this->lead, $type, ['payload_snapshot' => $document->notes['engagement_payload'], 'service_fee' => '999']);
            $this->assertStringContainsString('123.45', $html);
            $this->assertStringNotContainsString('999.00', $html);
        }
    }

    public function test_legacy_issued_service_without_a_snapshot_keeps_original_wording_when_previewed_and_signed(): void
    {
        $generator = app(EngagementDocumentGenerator::class);
        $token = str_repeat('l', 48);
        $this->lead->forceFill(['engagement_signing_token' => $token, 'engagement_sent_at' => now()])->save();
        foreach (['initial_consultation', 'oia'] as $type) {
            $document = $generator->generate($this->lead, $type, $this->settings($type));
            $legacySnapshot = $document->notes['engagement_payload'];
            unset($legacySnapshot['service_pricing']);
            Storage::disk('local')->put($document->file_path, $generator->pdfBinary($this->lead, $type, ['payload_snapshot' => $legacySnapshot]));
            $document->update(['notes' => null]);
            $url = "/engagement/{$token}/documents/{$document->id}";
            $preview = $this->get($url.'/preview')->assertOk()->assertDontSee('Professional fee (ex GST)');
            if ($type === 'oia') {
                $preview->assertSee('500.00 + GST');
            }
            $this->post($url.'/sign', [
                'signer_name' => 'Fixture Client',
                'signature_data' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            ])->assertRedirect()->assertSessionHasNoErrors();
            $text = (new Parser)->parseContent(Storage::disk('local')->get($document->file_path))->getText();
            $this->assertStringNotContainsString('Professional fee (ex GST)', $text);
            if ($type === 'oia') {
                $this->assertStringContainsString('500.00 + GST', $text);
            }
            $this->assertNotNull($document->fresh()->client_signed_at);
        }
    }

    public function test_legacy_issued_service_snapshots_keep_their_original_fee_wording(): void
    {
        $generator = app(EngagementDocumentGenerator::class);
        foreach (['initial_consultation', 'oia'] as $type) {
            $snapshot = $generator->snapshot($this->lead, $type, $this->settings($type) + ['service_fee' => '1234.56']);
            unset($snapshot['service_pricing']);
            $html = $generator->renderHtml($this->lead, $type, ['payload_snapshot' => $snapshot]);
            $this->assertStringContainsString('1,234.56', $html);
            $this->assertStringNotContainsString('Professional fee (ex GST)', $html);
            if ($type === 'oia') {
                $this->assertStringContainsString('1,234.56 + GST', $html);
            }
        }
    }

    public function test_service_fee_rejects_unsupported_precision_and_invalid_amounts(): void
    {
        foreach (['initial_consultation', 'oia'] as $type) {
            foreach (['12.345', '-1', '10000000'] as $fee) {
                $settings = $this->settings($type) + ['service_fee' => $fee, 'include_gst' => true];
                $this->postJson("/admin/leads/{$this->lead->id}/engagement/prepare", $settings)
                    ->assertUnprocessable()->assertJsonValidationErrors('service_fee');
                $this->getJson("/admin/leads/{$this->lead->id}/generate/engage_{$type}/preview?".http_build_query($settings))
                    ->assertUnprocessable()->assertJsonValidationErrors('service_fee');
            }
        }
        $this->assertDatabaseCount('lead_documents', 0);
        Mail::assertNothingOutgoing();
    }

    public function test_templates_autofill_case_and_selected_adviser(): void
    {
        $generator = app(EngagementDocumentGenerator::class);
        $html = $generator->renderHtml($this->lead, 'oia', ['signer_id' => $this->adviser->id]);
        foreach (['Fixture Middle Client', 'FIXTURE123', '10 Sample Street', 'fixture@example.test', 'Test Adviser', 'TEST12345', '500.00'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('Hendry DAI', $html);
        $html = $generator->renderHtml($this->lead, 'initial_consultation', $this->settings());
        foreach (['Fixture Middle Client', 'Test Adviser', '10:30', 'Pacific/Auckland', 'https://meet.google.com/abc-defg-hij', '250.00', 'NZD'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_missing_consultation_or_oia_fields_are_reported(): void
    {
        $data = $this->settings();
        unset($data['meeting_link']);
        $this->postJson("/admin/leads/{$this->lead->id}/engagement/prepare", $data)
            ->assertUnprocessable()->assertJsonValidationErrors('meeting_link');
        $this->lead->update(['passport_number' => null]);
        $this->postJson("/admin/leads/{$this->lead->id}/engagement/prepare", $this->settings('oia'))
            ->assertUnprocessable()->assertJsonValidationErrors('client_details');
        Mail::assertNothingOutgoing();
    }

    public function test_oia_accepts_the_existing_city_region_and_country_address(): void
    {
        $this->lead->update([
            'residence_address_line_1' => null,
            'residence_address_line_2' => null,
            'residence_city' => 'Cagayan de Oro City',
            'residence_state' => 'Misamis Oriental',
            'residence_country' => 'Philippines',
        ]);
        $address = 'Cagayan de Oro City, Misamis Oriental, Philippines';
        $html = app(EngagementDocumentGenerator::class)->renderHtml($this->lead, 'oia', ['signer_id' => $this->adviser->id]);
        $this->assertStringContainsString($address, $html);
        $this->prepare('oia');
        $this->assertDatabaseCount('lead_documents', 0);
        Mail::assertNothingOutgoing();
    }

    public function test_oia_still_reports_a_genuinely_empty_address(): void
    {
        $this->lead->update([
            'residence_address_line_1' => null,
            'residence_address_line_2' => null,
            'residence_city' => null,
            'residence_state' => null,
            'residence_country' => null,
        ]);
        $this->postJson("/admin/leads/{$this->lead->id}/engagement/prepare", $this->settings('oia'))
            ->assertUnprocessable()->assertJsonValidationErrors('client_details');
        Mail::assertNothingOutgoing();
    }

    public function test_review_is_silent_and_only_explicit_send_sends_exact_pack_once(): void
    {
        $pack = $this->save();
        $this->save('oia');
        $review = $this->postJson("/admin/leads/{$this->lead->id}/engagement/review", ['pack_id' => $pack['pack_id']])
            ->assertOk()->json();
        $this->assertCount(2, $review['documents']);
        $this->assertStringContainsString('fixture@example.test', implode(', ', $review['to']));
        Mail::assertNothingOutgoing();
        $url = "/admin/leads/{$this->lead->id}/engagement/send-reviewed";
        $this->postJson($url, ['token' => $review['token']])->assertOk();
        $this->postJson($url, ['token' => $review['token']])->assertUnprocessable();
        Mail::assertSentCount(1);
        Mail::assertSent(\App\Mail\ReviewedEngagementMail::class, function ($mail) use ($review) {
            return count($mail->files) === 2 && $mail->htmlBody === $review['html'];
        });
    }

    public function test_changed_attachment_or_recipient_invalidates_review(): void
    {
        $pack = $this->save();
        $review = $this->postJson("/admin/leads/{$this->lead->id}/engagement/review", ['pack_id' => $pack['pack_id']])->assertOk()->json();
        $this->lead->update(['email' => 'changed@example.test']);
        $this->postJson("/admin/leads/{$this->lead->id}/engagement/send-reviewed", ['token' => $review['token']])->assertUnprocessable();
        $review = $this->postJson("/admin/leads/{$this->lead->id}/engagement/review", ['pack_id' => $pack['pack_id']])->assertOk()->json();
        Storage::disk('local')->put(LeadDocument::first()->file_path, 'changed');
        $this->postJson("/admin/leads/{$this->lead->id}/engagement/send-reviewed", ['token' => $review['token']])->assertUnprocessable();
        Mail::assertNothingOutgoing();
    }

    public function test_another_staff_member_cannot_use_preparation_or_review_token(): void
    {
        $p = $this->prepare();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $this->postJson("/admin/leads/{$this->lead->id}/engagement/save", ['token' => $p['token']])->assertNotFound();
        Mail::assertNothingOutgoing();
    }

    public function test_portal_lists_separate_packs_and_scoped_signing_uses_saved_details(): void
    {
        $first = $this->save();
        $second = $this->save('oia');
        $this->get('/portal/immigration/cases/engagement')
            ->assertOk()->assertInertia(fn ($page) => $page->has('generated', 2)->where('generated.0.engagement_type', 'oia')->where('generated.0.doc_count', 2));
        $doc = LeadDocument::where('source_variant', 'engagement:oia')->firstOrFail();
        $notes = $doc->notes;
        $notes['engagement_sent_at'] = now()->toIso8601String();
        foreach (LeadDocument::where('notes->engagement_pack_id', $second['pack_id'])->get() as $file) {
            $file->update(['notes' => array_merge($file->notes, ['engagement_sent_at' => $notes['engagement_sent_at']])]);
        }
        $token = $doc->notes['engagement_signing_token'];
        $this->get("/engagement/{$token}")
            ->assertOk()->assertInertia(fn ($page) => $page->has('documents', 2));
        $doc = LeadDocument::where('source_variant', 'engagement:oia')->firstOrFail();
        $this->lead->update(['passport_number' => 'UPDATEDPASSPORT']);
        $this->get("/engagement/{$token}/documents/{$doc->id}/preview")
            ->assertOk()->assertSee('FIXTURE123')->assertDontSee('UPDATEDPASSPORT');
        Mail::assertNothingOutgoing();
    }

    public function test_saved_pack_cannot_be_changed_to_a_different_engagement_type(): void
    {
        $pack = $this->save();
        $settings = $this->settings('oia') + ['pack_id' => $pack['pack_id']];
        $this->postJson("/admin/leads/{$this->lead->id}/engagement/prepare", $settings)->assertUnprocessable();
        $this->assertDatabaseCount('lead_documents', 2);
    }

    public function test_signed_documents_cannot_be_regenerated(): void
    {
        $pack = $this->save();
        LeadDocument::where('source_variant', 'engagement:initial_consultation')->update(['client_signed_at' => now()]);
        $this->postJson("/admin/leads/{$this->lead->id}/engagement/prepare", $this->settings() + ['pack_id' => $pack['pack_id']])
            ->assertUnprocessable();
        $this->assertDatabaseCount('lead_documents', 2);
    }

    public function test_expired_signer_cannot_prepare(): void
    {
        $this->adviser->update(['iaa_licence_expiry' => now()->subDay()]);
        $this->postJson("/admin/leads/{$this->lead->id}/engagement/prepare", $this->settings())->assertUnprocessable();
        $this->assertDatabaseCount('lead_documents', 0);
        Mail::assertNothingOutgoing();
    }

    public function test_review_uses_the_actual_editable_template_and_all_recipients(): void
    {
        \App\Models\MessageTemplate::updateOrCreate(['key' => 'oia_engagement', 'department' => ''], [
            'name' => 'Migration Agreement', 'channels' => ['email'], 'is_active' => true,
            'email_subject' => 'Agreement for {{first_name}}',
            'email_body' => '<p>Hello {{first_name}}</p><p><a href="{{engagement_url}}">Review agreement</a></p>',
            'to_extra' => 'extra@example.test', 'cc' => 'cc@example.test', 'bcc' => 'bcc@example.test',
        ]);
        $pack = $this->save('oia');
        $review = $this->postJson("/admin/leads/{$this->lead->id}/engagement/review", ['pack_id' => $pack['pack_id']])->assertOk()->json();
        $this->assertSame('Agreement for Fixture', $review['subject']);
        $this->assertContains('extra@example.test', $review['to']);
        $this->assertContains('cc@example.test', $review['cc']);
        $this->assertContains('bcc@example.test', $review['bcc']);
        $this->assertStringContainsString('?pack='.$pack['pack_id'], $review['html']);
        Mail::assertNothingOutgoing();
    }

    public function test_legacy_generation_with_notify_true_never_sends_or_advances_to_sent(): void
    {
        \App\Models\EmailAutomationMessage::create([
            'event_key' => 'immigration.invoice.sent', 'recipient' => 'client', 'template_key' => 'migration_agreement', 'enabled' => true,
        ]);
        $this->lead->update(['immigration_stage' => 'For Assessment']);
        Mail::fake();
        $this->post("/admin/leads/{$this->lead->id}/engagement/generate", [
            'types' => ['written_agreement', 'invoice'], 'signer_id' => $this->adviser->id, 'notify' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame('For Assessment', $this->lead->fresh()->immigration_stage);
        Mail::assertNothingOutgoing();
    }

    public function test_consultation_defaults_use_the_clients_saved_booking(): void
    {
        \App\Models\Booking::create([
            'lead_id' => $this->lead->id, 'first_name' => 'Fixture', 'last_name' => 'Client',
            'email' => $this->lead->email, 'service_type' => 'immigration', 'status' => 'confirmed', 'consultant_name' => 'Test Adviser',
            'appointment_at' => '2026-11-05 02:30:00', 'client_timezone' => 'Pacific/Auckland',
            'meet_link' => 'https://meet.google.com/saved-booking',
        ]);
        $this->getJson("/admin/leads/{$this->lead->id}/engagement/defaults")->assertOk()
            ->assertJsonPath('consultation_date', '2026-11-05')->assertJsonPath('consultation_time', '15:30')
            ->assertJsonPath('meeting_link', 'https://meet.google.com/saved-booking');
        Mail::assertNothingOutgoing();
    }

    public function test_a_sent_pack_token_cannot_expose_another_unsent_pack(): void
    {
        $one = $this->save();
        $two = $this->save('oia');
        $review = $this->postJson("/admin/leads/{$this->lead->id}/engagement/review", ['pack_id' => $one['pack_id']])->assertOk()->json();
        $this->postJson("/admin/leads/{$this->lead->id}/engagement/send-reviewed", ['token' => $review['token']])->assertOk();
        $consultation = LeadDocument::where('source_variant', 'engagement:initial_consultation')->firstOrFail();
        $oia = LeadDocument::where('source_variant', 'engagement:oia')->firstOrFail();
        $token = $consultation->notes['engagement_signing_token'];
        $this->get("/engagement/{$token}")->assertOk()->assertInertia(fn ($page) => $page->has('documents', 2));
        $this->get("/engagement/{$token}/documents/{$oia->id}/download")->assertNotFound();
        $this->get('/engagement/'.$oia->notes['engagement_signing_token'])->assertNotFound();
        $legacyToken = $this->lead->fresh()->ensureEngagementSigningToken();
        $this->get("/engagement/{$legacyToken}/documents/{$oia->id}/download")->assertNotFound();
    }

    public function test_expired_adviser_invalidates_a_previously_reviewed_email(): void
    {
        $pack = $this->save();
        $review = $this->postJson("/admin/leads/{$this->lead->id}/engagement/review", ['pack_id' => $pack['pack_id']])->assertOk()->json();
        $this->adviser->update(['iaa_licence_expiry' => now()->subDay()]);
        $this->postJson("/admin/leads/{$this->lead->id}/engagement/send-reviewed", ['token' => $review['token']])->assertUnprocessable();
        Mail::assertNothingOutgoing();
    }

    public function test_invoice_workspace_keeps_usd_and_nzd_totals_separate(): void
    {
        $prepared = $this->postJson("/admin/leads/{$this->lead->id}/engagement/prepare", $this->settings() + ['service_currency' => 'USD'])->assertOk()->json();
        $this->postJson("/admin/leads/{$this->lead->id}/engagement/save", ['token' => $prepared['token']])->assertOk();
        $this->save('oia');
        $this->get('/portal/immigration/cases/invoice')->assertOk()->assertInertia(fn ($page) => $page
            ->has('generated', 2)->where('generated.0.currency', 'NZD')->where('generated.0.total_amount', 575)
            ->where('generated.1.currency', 'USD')->where('generated.1.total_amount', 250));
    }

    public function test_fallback_email_contains_an_exact_valid_signing_url(): void
    {
        \App\Models\MessageTemplate::where('key', 'migration_agreement')->delete();
        $pack = $this->save('oia');
        $review = $this->postJson("/admin/leads/{$this->lead->id}/engagement/review", ['pack_id' => $pack['pack_id']])->assertOk()->json();
        $doc = LeadDocument::where('source_variant', 'engagement:oia')->firstOrFail();
        $dom = new \DOMDocument;
        @$dom->loadHTML($review['html']);
        $urls = [];
        foreach ($dom->getElementsByTagName('a') as $anchor) {
            $urls[] = $anchor->getAttribute('href');
        }
        $this->assertContains(rtrim(config('app.url'), '/').'/engagement/'.$doc->notes['engagement_signing_token'].'?pack='.$pack['pack_id'], $urls);
    }

    public function test_working_prescreening_leads_keep_access_to_the_shared_builder(): void
    {
        $this->lead->update(['is_immigration_case' => false]);
        \App\Models\PreScreening::create(['lead_id' => $this->lead->id, 'subject_type' => Lead::class, 'subject_id' => $this->lead->id, 'status' => 'new']);
        $this->prepare();
        $this->assertDatabaseCount('lead_documents', 0);
        Mail::assertNothingOutgoing();
    }

    public function test_family_middle_names_appear_in_the_written_agreement_and_invoice(): void
    {
        $visa = VisaType::create([
            'code' => 'workflow_family', 'name' => 'Sample Family Visa', 'category' => 'Visitor',
            'active' => true, 'professional_fees' => 900, 'inz_application_fee' => 441,
        ]);
        $this->lead->update(['inz_visa_type' => $visa->name]);
        $linkedLead = Lead::create([
            'first_name' => 'Taylor', 'middle_name' => 'River', 'last_name' => 'Client',
            'email' => 'linked@example.test', 'is_immigration_case' => true, 'inz_visa_type' => $visa->name,
        ]);
        $this->lead->dependents()->createMany([
            ['relationship' => 'partner', 'linked_lead_id' => $linkedLead->id, 'in_agreement' => true],
            [
                'relationship' => 'child', 'visa_type_id' => $visa->id, 'in_agreement' => true,
                'first_name' => 'Morgan', 'middle_name' => 'Lee', 'family_name' => 'Client',
            ],
            [
                'relationship' => 'child', 'visa_type_id' => $visa->id, 'in_agreement' => true,
                'first_name' => 'Jordan', 'family_name' => 'Client',
            ],
        ]);

        $agreements = app(EngagementDocumentGenerator::class);
        $invoices = app(InvoiceGenerator::class);
        $parser = new Parser;
        $documents = [
            $agreements->renderHtml($this->lead, 'written_agreement'),
            $invoices->renderHtml($this->lead),
            $parser->parseContent($agreements->pdfBinary($this->lead, 'written_agreement'))->getText(),
            $parser->parseContent($invoices->pdfBinary($this->lead))->getText(),
        ];

        foreach ($documents as $content) {
            $this->assertStringContainsString('Fixture Middle Client', $content);
            $this->assertStringContainsString('Taylor River Client', $content);
            $this->assertStringContainsString('Morgan Lee Client', $content);
            $this->assertStringContainsString('Jordan Client', $content);
        }
    }

    public function test_engagement_invoice_discloses_included_gst_without_adding_it_to_the_total(): void
    {
        $visa = VisaType::create(['code' => 'TEST-GST', 'name' => 'GST Test Visa', 'active' => true]);
        $this->lead->forceFill([
            'inz_visa_type' => $visa->name, 'principal_fee_override' => 1800, 'principal_disbursement_override' => 1630,
        ])->save();
        $base = "/admin/leads/{$this->lead->id}";
        $preview = "{$base}/generate/engage_invoice/preview?engagement_type=immigration_advice";
        $this->get($preview.'&include_gst=1')->assertOk()
            ->assertSeeTextInOrder(['2,070.00', '1,630.00', 'Includes GST (15%)', '270.00', 'TOTAL NZD', '3,700.00']);
        $this->get($preview.'&include_gst=0')->assertOk()
            ->assertDontSeeText('Includes GST (15%)')->assertSeeText('3,430.00');

        $settings = array_replace($this->settings('immigration_advice'), [
            'types' => ['written_agreement', 'invoice'], 'include_gst' => true,
        ]);
        $prepared = $this->postJson("{$base}/engagement/prepare", $settings)->assertOk()->json();
        $preparedInvoice = collect($prepared['documents'])->firstWhere('type', 'invoice');
        $pdf = $this->get($preparedInvoice['preview_url'].'?download=1')->assertOk()->getContent();
        $text = (new Parser)->parseContent($pdf)->getText();
        $this->assertMatchesRegularExpression('/Includes GST \(15%\)\s+270\.00\s+TOTAL NZD\s+3,700\.00/', $text);

        $this->postJson("{$base}/engagement/save", ['token' => $prepared['token']])->assertOk();
        $invoice = LeadDocument::where('source_variant', 'invoice')->sole();
        $this->assertEquals(3700, $invoice->invoice_total);
        $this->assertSame($pdf, Storage::disk('local')->get($invoice->file_path));
        Mail::assertNothingOutgoing();
    }

    public function test_new_engagement_invoice_keeps_descriptions_when_fees_are_unconfigured(): void
    {
        $visa = VisaType::create(['code' => 'TEST-UNPRICED', 'name' => 'Unpriced Visa', 'active' => true]);
        $this->lead->update(['inz_visa_type' => $visa->name]);
        $base = "/admin/leads/{$this->lead->id}";
        $preview = "{$base}/generate/engage_invoice/preview?engagement_type=immigration_advice";
        $this->get($preview)->assertOk()
            ->assertSeeText('Consulting and Service Fee - [Unpriced Visa Application]')
            ->assertSeeText('Disbursement - INZ [Unpriced Visa]');

        $settings = $this->settings('immigration_advice');
        $settings['types'] = ['written_agreement', 'invoice'];
        $draft = $this->postJson("{$base}/engagement/prepare", $settings)->assertOk()->json();
        $this->postJson("{$base}/engagement/save", ['token' => $draft['token']])->assertOk();

        $invoice = LeadDocument::where('source_variant', 'invoice')->sole();
        $pdf = (new Parser)->parseContent(Storage::disk('local')->get($invoice->file_path))->getText();
        $this->assertStringContainsString('Consulting and Service Fee', $pdf);
        $this->assertStringContainsString('Disbursement - INZ', $pdf);
        $this->assertEquals(0, $invoice->invoice_total);
        $this->assertNull($this->lead->fresh()->principal_fee_override);
        $this->assertNull($this->lead->fresh()->principal_disbursement_override);
        Mail::assertNothingOutgoing();
    }

    public function test_engagement_invoice_shows_explicit_zero_fees_in_preview_and_pdf(): void
    {
        $visa = VisaType::create(['code' => 'TEST-TVNP', 'name' => 'Transfer eVisa to New Passport', 'active' => true]);
        $this->lead->forceFill([
            'inz_visa_type' => $visa->name,
            'principal_fee_override' => 0,
        ])->save();
        $base = "/admin/leads/{$this->lead->id}";
        $preview = "{$base}/generate/engage_invoice/preview?engagement_type=immigration_advice";
        $this->get($preview)->assertOk()->assertSeeText('Consulting and Service Fee')->assertSeeText('Disbursement - INZ');

        $this->lead->forceFill(['principal_disbursement_override' => 0])->save();
        $this->get($preview)->assertOk()->assertSeeText('Consulting and Service Fee')->assertSeeText('Disbursement - INZ');

        $settings = $this->settings('immigration_advice');
        $settings['types'] = ['written_agreement', 'invoice'];
        $first = $this->postJson("{$base}/engagement/prepare", $settings)->assertOk()->json();
        $this->postJson("{$base}/engagement/save", ['token' => $first['token']])->assertOk();
        $draft = $this->postJson("{$base}/engagement/prepare", $settings + ['pack_id' => $first['pack_id']])->assertOk()->json();
        $this->postJson("{$base}/engagement/save", ['token' => $draft['token']])->assertOk();

        $invoice = LeadDocument::where('source_variant', 'invoice')->sole();
        $pdf = (new Parser)->parseContent(Storage::disk('local')->get($invoice->file_path))->getText();
        $this->assertStringContainsString('Consulting and Service Fee', $pdf);
        $this->assertStringContainsString('Disbursement - INZ', $pdf);
        $this->assertStringContainsString('Transfer eVisa to New Passport', $pdf);
        $this->assertEquals(0, $invoice->invoice_total);
        $this->assertSame([], app(InvoiceGenerator::class)->payload($this->lead->fresh())['items']);
        Mail::assertNothingOutgoing();
    }

    public function test_standard_immigration_pack_retains_its_three_supporting_documents(): void
    {
        \App\Models\VisaType::create(['code' => 'workflow_visitor', 'name' => 'Sample Visa', 'category' => 'Visitor', 'active' => true, 'professional_fees' => 900, 'inz_application_fee' => 441]);
        $this->lead->update(['inz_visa_type' => 'Sample Visa']);
        $data = $this->settings('immigration_advice');
        $data['types'] = ['written_agreement', 'invoice', 'professional_standards', 'code_of_conduct', 'complaints_procedure'];
        $p = $this->postJson("/admin/leads/{$this->lead->id}/engagement/prepare", $data)->assertOk()->json();
        $this->assertCount(5, $p['documents']);
        $this->assertEquals(1341, $p['total']);
        $this->postJson("/admin/leads/{$this->lead->id}/engagement/save", ['token' => $p['token']])->assertOk();
        $this->assertDatabaseCount('lead_documents', 5);
        Mail::assertNothingOutgoing();
    }
}
