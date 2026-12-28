<?php

namespace Tests\Feature\Immigration;

use App\Mail\ReviewedCaseInvoiceMail;
use App\Models\ActivityLog;
use App\Models\CaseInvoiceDraft;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\EmailAutomationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class CaseInvoiceDraftTest extends TestCase
{
    use RefreshDatabase;

    public function test_case_invoice_discloses_gst_for_taxable_lines_without_changing_the_amount_due(): void
    {
        Mail::fake();
        $this->actingAs(User::factory()->create(['role' => 'immigration_manager']));
        $lead = Lead::create(['first_name' => 'Invoice', 'last_name' => 'Example', 'email' => 'invoice@example.test', 'is_immigration_case' => true]);
        $base = "/admin/leads/{$lead->id}/invoice";
        $items = [
            ['description' => 'Edited service fee', 'quantity' => 2, 'unit_price' => 1035, 'includes_gst' => true],
            ['description' => 'INZ disbursement', 'quantity' => 1, 'unit_price' => 1630, 'includes_gst' => false],
        ];
        $query = http_build_query(['items' => json_encode($items)]);
        $this->get($base.'/preview?include_gst=1&'.$query)->assertOk()
            ->assertSeeTextInOrder(['2,070.00', '1,630.00', 'TOTAL NZD', '3,700.00', 'Includes GST (15%)', '270.00']);
        $this->get($base.'/preview?include_gst=0&'.$query)->assertOk()
            ->assertSeeText('3,700.00')->assertDontSeeText('Includes GST (15%)');

        $draft = $this->postJson($base.'/generate', ['items' => $items, 'include_gst' => true])
            ->assertOk()->assertJsonPath('options.items.0.includes_gst', true)->json();
        $review = $this->getJson($base.'/drafts/'.$draft['draft_key'].'/review?revision='.$draft['revision'])->assertOk()->json();
        $pdf = $this->get($review['pdf_url'])->assertOk()->getContent();
        $text = (new Parser)->parseContent($pdf)->getText();
        $this->assertMatchesRegularExpression('/Includes GST \(15%\)\s+270\.00/', $text);
        $this->assertMatchesRegularExpression('/TOTAL NZD\s+3,700\.00/', $text);
        $this->assertEquals(3700, CaseInvoiceDraft::sole()->total);
        Mail::assertNothingOutgoing();
    }

    public function test_preview_save_reopen_edit_and_cancel_leave_invoice_private_and_confirmation_queues_the_reviewed_pdf_once(): void
    {
        Mail::fake();
        Storage::fake('local');
        $this->mock(EmailAutomationService::class)->shouldNotReceive('fire');
        $this->actingAs(User::factory()->create(['role' => 'immigration_manager']));
        $lead = Lead::create([
            'first_name' => 'Invoice', 'last_name' => 'Test',
            'email' => 'invoice@example.test', 'is_immigration_case' => true,
        ]);
        MessageTemplate::create([
            'key' => 'send_invoice', 'name' => 'Send Invoice',
            'channels' => ['email', 'sms'], 'is_active' => true,
            'email_subject' => 'Invoice for {{first_name}}', 'email_body' => 'Please see your invoice.',
            'cc' => 'other@example.test', 'to_extra' => 'also@example.test',
        ]);

        $base = "/admin/leads/{$lead->id}/invoice";
        $payload = $this->invoiceData();
        $this->get($base.'/preview?'.http_build_query([
            ...$payload, 'items' => json_encode($payload['items']),
        ]))->assertOk()->assertSee('Initial service');

        $first = $this->postJson($base.'/generate', $payload)->assertOk()->json();
        $draftUrl = $base.'/drafts/'.$first['draft_key'];
        $this->get('/portal/immigration/cases/invoice')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('portal/immigration/Invoice')
            ->where('drafts.0.draft_key', $first['draft_key'])
            ->where('drafts.0.options.items.0.description', 'Initial service')
            ->where('nextNumber', 'INV-0901')
            ->has('generated', 0)
        );
        $review = $this->getJson($draftUrl.'/review?revision='.$first['revision'])
            ->assertOk()->assertJsonPath('recipient', 'invoice@example.test')->json();
        $this->get($review['pdf_url'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->postJson($draftUrl.'/send')->assertUnprocessable();

        $payload['items'][0] = ['description' => 'Revised service', 'quantity' => 2, 'unit_price' => 175];
        $second = $this->postJson($base.'/generate', [
            ...$payload, 'draft_key' => $first['draft_key'], 'revision' => $first['revision'],
        ])->assertOk()->assertJsonPath('options.items.0.description', 'Revised service')->json();
        $this->assertNotSame($first['revision'], $second['revision']);
        $this->postJson($draftUrl.'/send', ['review' => $review['review']])->assertUnprocessable();
        $this->assertDatabaseCount('case_invoice_drafts', 1);
        $this->assertDatabaseCount('lead_documents', 0);
        $this->assertDatabaseCount('finance_receivables', 0);
        $this->assertDatabaseCount('message_logs', 0);
        Mail::assertNothingOutgoing();

        $review = $this->getJson($draftUrl.'/review?revision='.$second['revision'])->assertOk()->json();
        $lead->update(['email' => 'changed@example.test']);
        $this->postJson($draftUrl.'/send', ['review' => $review['review']])->assertUnprocessable();
        Mail::assertNothingOutgoing();
        $review = $this->getJson($draftUrl.'/review?revision='.$second['revision'])
            ->assertOk()->assertJsonPath('recipient', 'changed@example.test')->json();
        $pdf = $this->get($review['pdf_url'])->assertOk()->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);

        $this->postJson($draftUrl.'/send', ['review' => $review['review']])->assertOk();
        $this->postJson($draftUrl.'/send', ['review' => $review['review']])->assertUnprocessable();
        $this->postJson($base.'/generate', [
            ...$payload, 'draft_key' => $second['draft_key'], 'revision' => $second['revision'],
        ])->assertUnprocessable();

        $doc = LeadDocument::sole();
        $this->assertSame($pdf, Storage::disk('local')->get($doc->file_path));
        $this->assertEquals(350, $doc->invoice_total);
        $this->assertNotNull(CaseInvoiceDraft::sole()->sent_at);
        $this->assertDatabaseHas('finance_receivables', ['invoice_document_id' => $doc->id, 'amount' => 350]);
        Mail::assertNothingSent();
        Mail::assertQueued(ReviewedCaseInvoiceMail::class, 1);
        Mail::assertQueued(ReviewedCaseInvoiceMail::class, fn (ReviewedCaseInvoiceMail $message) =>
            $message->hasTo('changed@example.test') && ! $message->hasTo('also@example.test')
            && ! $message->hasCc('other@example.test')
            && $message->attachmentFiles === [['pdf_bytes' => base64_encode($pdf), 'name' => 'Invoice INV-900.pdf']]
            && $message instanceof \Illuminate\Contracts\Queue\ShouldBeEncrypted
        );
    }

    public function test_review_token_cannot_be_reused_by_another_staff_user_or_for_another_case(): void
    {
        Mail::fake();
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $lead = Lead::create(['first_name' => 'Test', 'last_name' => 'Client', 'email' => 'invoice@example.test', 'is_immigration_case' => true]);
        $otherLead = Lead::create(['first_name' => 'Other', 'last_name' => 'Client', 'email' => 'other@example.test', 'is_immigration_case' => true]);
        $base = "/admin/leads/{$lead->id}/invoice";
        $draft = $this->postJson($base.'/generate', $this->invoiceData())->assertOk()->json();
        $key = $draft['draft_key'];
        $draftUrl = $base.'/drafts/'.$key;
        $review = $this->getJson($draftUrl.'/review?revision='.$draft['revision'])->assertOk()->json();

        $this->postJson("/admin/leads/{$otherLead->id}/invoice/drafts/{$key}/send", ['review' => $review['review']])
            ->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->postJson($draftUrl.'/send', ['review' => $review['review']])->assertUnprocessable();
        $this->assertDatabaseCount('lead_documents', 0);
        Mail::assertNothingOutgoing();
    }

    public function test_finance_draft_removal_requires_a_separate_grant_and_only_removes_the_selected_revision(): void
    {
        $this->withoutVite();
        Mail::fake();
        $finance = User::factory()->create(['role' => 'finance']);
        $this->actingAs($finance);
        $lead = Lead::create(['first_name' => 'Test', 'last_name' => 'Client', 'is_immigration_case' => true]);
        $other = Lead::create(['first_name' => 'Other', 'last_name' => 'Case', 'is_immigration_case' => true]);
        $draft = $this->postJson("/admin/leads/{$lead->id}/invoice/generate", $this->invoiceData())->assertOk()->json();
        $otherDraft = $this->postJson("/admin/leads/{$lead->id}/invoice/generate", [
            ...$this->invoiceData(), 'invoice_number' => 'INV-901',
        ])->assertOk()->json();
        $key = $draft['draft_key'];
        $url = "/portal/finance/invoice/drafts/{$lead->id}/{$key}";
        $revision = ['revision' => $draft['revision']];

        $this->get('/portal/finance/invoice')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('financeWorkspace', true)->where('canDeleteInvoiceDrafts', false));
        $this->deleteJson($url, $revision)->assertForbidden();

        $finance->update(['module_permissions' => ['finance_invoice_draft_removal']]);
        $this->get('/portal/finance/invoice')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canDeleteInvoiceDrafts', true)->has('drafts', 2));
        $this->deleteJson("/portal/finance/invoice/drafts/{$other->id}/{$key}", $revision)->assertNotFound();
        $this->deleteJson($url, ['revision' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertDatabaseCount('case_invoice_drafts', 2);

        $this->from('/portal/finance/invoice')->delete($url, $revision)->assertRedirect('/portal/finance/invoice');
        $this->assertDatabaseMissing('case_invoice_drafts', ['draft_key' => $key]);
        $this->assertDatabaseHas('case_invoice_drafts', ['draft_key' => $otherDraft['draft_key']]);
        $this->deleteJson($url, $revision)->assertNotFound();
        $this->assertDatabaseCount('finance_receivables', 0);
        $this->assertDatabaseCount('lead_documents', 0);
        $log = ActivityLog::where('action', 'finance.invoice_draft_deleted')->sole();
        $this->assertSame($finance->id, $log->user_id);
        $this->assertSame('INV-900', $log->properties['invoice_number']);
        Mail::assertNothingOutgoing();
    }

    public function test_finance_draft_removal_protects_sent_invoices_even_for_an_admin_with_the_grant(): void
    {
        $this->actingAs(User::factory()->create([
            'role' => 'admin', 'module_permissions' => ['finance_invoice_draft_removal'],
        ]));
        $lead = Lead::create(['first_name' => 'Test', 'last_name' => 'Client', 'is_immigration_case' => true]);
        $draft = $this->postJson("/admin/leads/{$lead->id}/invoice/generate", $this->invoiceData())->assertOk()->json();
        CaseInvoiceDraft::where('draft_key', $draft['draft_key'])->update(['sent_at' => now()]);

        $this->deleteJson("/portal/finance/invoice/drafts/{$lead->id}/{$draft['draft_key']}", [
            'revision' => $draft['revision'],
        ])->assertUnprocessable()->assertJsonValidationErrors('draft');
        $this->assertDatabaseHas('case_invoice_drafts', ['draft_key' => $draft['draft_key']]);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'finance.invoice_draft_deleted']);
    }

    private function invoiceData(): array
    {
        return [
            'draft_key' => (string) Str::uuid(),
            'invoice_number' => 'INV-900', 'invoice_date' => '2026-12-03', 'due_date' => '2026-12-10',
            'items' => [['description' => 'Initial service', 'quantity' => 1, 'unit_price' => 250]],
        ];
    }
}
