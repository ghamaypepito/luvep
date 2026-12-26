<?php

namespace Tests\Feature;

use App\Models\CaseFinancePayment;
use App\Models\FinanceReceivable;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UnifiedCrmPaymentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_scoped_payments_and_pdf_with_mirrored_receipt(): void
    {
        $this->app['env'] = 'local';
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $lead = Lead::create(['first_name' => 'Invoice','last_name' => 'Test']);
        $other = Lead::create(['first_name' => 'Another','last_name' => 'Person']);
        $doc = $lead->documents()->make(['original_name' => 'Invoice.pdf', 'file_path' => 'sample.pdf',
            'mime' => 'application/pdf', 'source' => 'generated', 'source_variant' => 'invoice',
            'invoice_number' => 'INV-10', 'invoice_total' => 1000]);
        $doc->saveQuietly();
        Storage::disk('local')->put('sample.pdf', '%PDF-original');
        $ar = FinanceReceivable::create(['lead_id' => $lead->id, 'invoice_document_id' => $doc->id,
            'invoice_no' => 'INV-10', 'client_name' => 'Test', 'currency' => 'NZD', 'amount' => 1000,
            'issue_date' => today(), 'due_date' => today()->addWeek(), 'status' => 'sent']);
        $payment = CaseFinancePayment::make(['lead_id' => $lead->id, 'invoice_document_id' => $doc->id,
            'amount' => 250.25, 'currency' => 'NZD', 'reference' => 'ABC', 'paid_at' => today()]);
        $payment->saveQuietly();
        $ar->payments()->create(['amount' => 250.25, 'reference' => 'ABC (CFP-'.$payment->id.')', 'paid_on' => today()]);
        $path = '/portal/unified-crm/contacts/'.$lead->id.'/payments';
        $data = $this->getJson($path)->assertOk()->assertJsonCount(1, 'invoices')->assertJsonCount(1, 'history')
            ->assertJsonPath('invoices.0.status', 'partial')->assertJsonPath('invoices.0.paid', 25025)
            ->assertJsonPath('invoices.0.outstanding', 74975)->assertJsonPath('history.0.reference', 'ABC')
            ->assertJsonPath('invoices.0.services', ['Immigration'])->assertDontSee('sample.pdf');
        $url = $data->json('invoices.0.previewUrl');
        $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame('%PDF-original', file_get_contents($response->baseResponse->getFile()->getPathname()));
        $otherPath = '/portal/unified-crm/contacts/'.$other->id.'/payments';
        $this->getJson($otherPath)->assertJsonCount(0, 'invoices')->assertJsonCount(0, 'history');
        $this->get(str_replace($path, $otherPath, $url))->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'sales', 'is_active' => true]));
        $this->getJson($path)->assertForbidden();
        $this->getJson($url)->assertForbidden();
    }

    public function test_ledger_summary_and_unposted_portal_invoice_are_distinct(): void
    {
        $this->app['env'] = 'local';
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $lead = Lead::create(['first_name' => 'Invoice','last_name' => 'Test']);
        FinanceReceivable::create(['lead_id' => $lead->id, 'invoice_no' => 'INV-20', 'client_name' => 'Test',
            'currency' => 'PHP', 'amount' => 12000, 'description' => 'Education and English',
            'issue_date' => today()->subWeek(), 'due_date' => today()->subDay(), 'status' => 'sent']);
        $lead->documents()->make(['original_name' => 'Invoice.pdf', 'file_path' => 'test.pdf',
            'source' => 'generated', 'source_variant' => 'invoice', 'invoice_number' => 'INV-21',
            'invoice_total' => 230, 'notes' => ['invoice_finance' => ['draft' => true]]])->saveQuietly();
        $path = '/portal/unified-crm/contacts/'.$lead->id.'/payments';
        $data = $this->getJson($path)->assertOk()->assertJsonCount(2, 'invoices')
            ->assertJsonPath('invoices.0.status', 'overdue')->assertJsonPath('invoices.0.services', ['Education','English'])
            ->assertJsonPath('invoices.0.currency', 'PHP')->assertJsonPath('invoices.1.status', 'draft')
            ->assertJsonPath('invoices.1.outstanding', null);
        $pdf = $this->get($data->json('invoices.0.previewUrl'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->app['env'] = 'production';
        config(['services.unified_crm.enabled' => false]);
        $this->getJson($path)->assertNotFound();
    }

    public function test_payment_is_scoped_atomic_and_logged_once_per_receipt(): void
    {
        $this->app['env'] = 'local';
        $user = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $lead = Lead::create(['first_name' => 'Payment', 'last_name' => 'Test']);
        $other = Lead::create(['first_name' => 'Other', 'last_name' => 'Person']);
        $ar = FinanceReceivable::create(['lead_id' => $lead->id, 'invoice_no' => 'INV-30', 'client_name' => 'Test',
            'currency' => 'PHP', 'amount' => 100, 'issue_date' => today(), 'due_date' => today()->addWeek(), 'status' => 'sent']);
        $this->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $url = '/portal/unified-crm/contacts/'.$lead->id.'/payments/finance-'.$ar->id;
        $data = ['amount' => '40.55', 'paid_on' => today()->toDateString(), 'method' => 'Bank transfer',
            'reference' => 'TEST-1', 'currency' => 'PHP', 'expected' => 10000, 'number' => 'INV-30'];
        $this->actingAs(User::factory()->create(['role' => 'sales', 'is_active' => true]));
        $this->postJson($url, $data)->assertForbidden();
        $this->actingAs($user);
        $this->postJson(str_replace('/contacts/'.$lead->id.'/', '/contacts/'.$other->id.'/', $url), $data)->assertNotFound();
        foreach (['0', '1.001', '100.01'] as $amount) {
            $this->postJson($url, ['amount' => $amount] + $data)->assertUnprocessable();
        }
        $ar->update(['status' => 'void']);
        $this->postJson($url, $data)->assertConflict();
        $ar->update(['status' => 'sent']);
        $this->postJson($url, $data)->assertOk()->assertJsonPath('invoices.0.outstanding', 5945)
            ->assertJsonPath('activity.actor', $user->name)->assertJsonPath('activity.title', 'Payment recorded')
            ->assertJsonPath('activity.changes.0.old', 'PHP 100.00')->assertJsonPath('activity.changes.0.new', 'PHP 59.45');
        $this->postJson($url, $data)->assertConflict();
        $data['expected'] = 5945;
        $this->postJson($url, $data)->assertUnprocessable();
        $this->postJson($url, ['amount' => '59.45', 'reference' => 'TEST-2'] + $data)->assertOk()
            ->assertJsonCount(2, 'history')->assertJsonPath('invoices.0.status', 'paid')->assertJsonPath('invoices.0.outstanding', 0);
        $this->assertSame('paid', $ar->fresh()->status);
        $events = app(\App\Services\UnifiedCrmLeadActivity::class)->history([$lead->id], true);
        $this->assertSame('finance-'.$ar->id, $events[$lead->id][0]['invoiceId']);
        $this->assertSame('finance-'.$ar->id, $events[$lead->id][1]['invoiceId']);
        $this->assertCount(2, collect($events[$lead->id])->where('title', 'Payment recorded'));
    }
}
