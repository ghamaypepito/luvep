<?php

namespace Tests\Feature\Immigration;

use App\Models\CasePaymentRefund;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use App\Notifications\CaseRefundRequested;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class CaseRefundAlertsTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_pending_refund_sends_one_email_and_notifies_only_dev(): void
    {
        config(['refund_notifications.enabled' => true, 'mail.default' => 'array']);
        $dev = User::factory()->create(['email' => 'dev@dimmigration.co']);
        $cc = collect(['eireen@dimmigration.co', 'finance@luvep.com', 'dinah@luvep.com'])
            ->map(fn ($email) => User::factory()->create(['email' => $email]));
        $finance = User::factory()->create(['role' => 'finance']);
        $this->actingAs($finance);
        $lead = Lead::create(['first_name' => 'Synthetic', 'last_name' => 'Alert', 'lead_id' => 'QA-REFUND', 'is_immigration_case' => true]);
        $invoice = LeadDocument::create([
            'lead_id' => $lead->id, 'original_name' => 'QA.pdf', 'file_path' => 'qa/invoice.pdf', 'mime' => 'application/pdf',
            'size' => 10, 'source' => 'generated', 'source_variant' => 'invoice',
            'status' => 'Approved', 'invoice_total' => 500, 'invoice_number' => 'QA-INV-500', 'notes' => ['engagement_currency' => 'NZD'],
        ]);
        $payment = $invoice->invoicePayments()->create([
            'lead_id' => $lead->id, 'amount' => 500, 'paid_at' => now()->subDay()->toDateString(),
            'currency' => 'NZD', 'finance_verified' => true,
        ]);
        $url = "/clients/{$lead->id}/payment-refunds";
        $data = [
            'invoice_id' => $invoice->id, 'receipt' => 'case:'.$payment->id, 'amount' => '100.00', 'currency' => 'NZD',
            'reason' => 'Synthetic withdrawal', 'request_key' => (string) Str::uuid(),
        ];
        $transport = Mail::mailer('array')->getSymfonyTransport();
        $this->getJson($url.'?currency=NZD')->assertOk();
        $this->postJson($url, array_replace($data, ['amount' => 501]))->assertUnprocessable();
        $this->artisan('refunds:dispatch-alerts')->assertSuccessful();
        $this->assertCount(0, $transport->messages());

        $id = $this->postJson($url, $data)->assertCreated()->json('id');
        $this->postJson($url, $data)->assertCreated()->assertJsonPath('id', $id);
        $this->assertSame('pending', CasePaymentRefund::findOrFail($id)->status);
        $this->artisan('refunds:dispatch-alerts')->assertSuccessful();

        $message = $transport->messages()->sole()->getOriginalMessage();
        $this->assertSame(['dev@dimmigration.co'], array_map(fn ($address) => $address->getAddress(), $message->getTo()));
        $this->assertSame($cc->pluck('email')->all(), array_map(fn ($address) => $address->getAddress(), $message->getCc()));
        $this->assertStringContainsString('QA-INV-500', $message->getTextBody());
        $this->assertStringContainsString('NZD 100.00', $message->getTextBody());
        $this->assertStringContainsString('Synthetic withdrawal', $message->getTextBody());
        $this->assertStringContainsString($finance->name, html_entity_decode($message->getTextBody()));
        $this->assertSame("/portal/immigration/cases/{$lead->id}/profile", $dev->notifications()->where('type', CaseRefundRequested::class)->sole()->data['link']);
        foreach ($cc->push($finance) as $user) {
            $this->assertFalse($user->notifications()->where('type', CaseRefundRequested::class)->exists());
        }

        $this->postJson($url."/$id/complete", [
            'refunded_on' => now()->toDateString(), 'transfer_reference' => 'QA-REFUND-OUT',
        ])->assertNoContent();
        $this->artisan('refunds:dispatch-alerts')->assertSuccessful();
        $this->assertCount(1, $transport->messages());
        $this->assertSame(1, $dev->notifications()->where('type', CaseRefundRequested::class)->count());
        $this->assertDatabaseCount('case_payment_refunds', 1);
    }
}
