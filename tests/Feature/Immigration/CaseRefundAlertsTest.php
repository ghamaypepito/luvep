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

    public function test_refund_request_notifies_dev_and_client_emails_follow_approval_and_completion(): void
    {
        config(['refund_notifications.enabled' => true, 'mail.default' => 'array']);
        $dev = User::factory()->create(['email' => 'dev@dimmigration.co', 'role' => 'super_admin']);
        $cc = collect(['eireen@dimmigration.co', 'finance@luvep.com', 'dinah@luvep.com'])
            ->map(fn ($email) => User::factory()->create(['email' => $email]));
        $finance = User::factory()->create(['role' => 'finance']);
        $this->actingAs($finance);
        $lead = Lead::create(['first_name' => 'Synthetic', 'last_name' => 'Alert', 'lead_id' => 'QA-REFUND', 'is_immigration_case' => true, 'email' => 'refund-client@example.test']);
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
        $this->assertSame('requested', CasePaymentRefund::findOrFail($id)->status);
        $this->assertDatabaseCount('case_refund_client_emails', 0);
        $this->artisan('refunds:dispatch-alerts')->assertSuccessful();

        $message = $transport->messages()->sole()->getOriginalMessage();
        $this->assertSame(['dev@dimmigration.co'], array_map(fn ($address) => $address->getAddress(), $message->getTo()));
        $this->assertSame($cc->pluck('email')->all(), array_map(fn ($address) => $address->getAddress(), $message->getCc()));
        $this->assertStringContainsString('QA-INV-500', $message->getTextBody());
        $this->assertStringContainsString('NZD 100.00', $message->getTextBody());
        $this->assertStringContainsString('Synthetic withdrawal', $message->getTextBody());
        $this->assertStringContainsString($finance->name, html_entity_decode($message->getTextBody()));
        $this->assertSame("/admin/refund-requests?refund=$id", $dev->notifications()->where('type', CaseRefundRequested::class)->sole()->data['link']);
        foreach ($cc->push($finance) as $user) {
            $this->assertFalse($user->notifications()->where('type', CaseRefundRequested::class)->exists());
        }

        $this->actingAs($dev)->post("/admin/refund-requests/$id/approve")->assertRedirect();
        $this->post("/admin/refund-requests/$id/approve")->assertRedirect();
        $this->artisan('refunds:dispatch-alerts')->assertSuccessful();
        $this->assertCount(2, $transport->messages());
        $approved = $transport->messages()->last()->getOriginalMessage();
        $this->assertSame('Your refund request has been approved', $approved->getSubject());
        $this->assertSame('refund-client@example.test', $approved->getTo()[0]->getAddress());
        $this->assertSame(
            ['dev@dimmigration.co', 'eireen@dimmigration.co', 'finance@luvep.com', 'dinah@luvep.com'],
            array_map(fn ($address) => $address->getAddress(), $approved->getCc()),
        );
        $this->assertStringContainsString('NZD 100.00', $approved->getTextBody());
        $this->assertStringNotContainsString('Synthetic withdrawal', $approved->getTextBody());

        $transfer = ['refunded_on' => now()->toDateString(), 'transfer_reference' => 'QA-REFUND-OUT'];
        $this->actingAs($finance)->postJson($url."/$id/complete", $transfer)->assertNoContent();
        $this->postJson($url."/$id/complete", $transfer)->assertNoContent();
        $this->artisan('refunds:dispatch-alerts')->assertSuccessful();
        $this->assertCount(3, $transport->messages());
        $completed = $transport->messages()->last()->getOriginalMessage();
        $this->assertSame('Your refund has been sent', $completed->getSubject());
        $this->assertSame('refund-client@example.test', $completed->getTo()[0]->getAddress());
        $this->assertSame([], $completed->getCc());
        $this->assertStringContainsString('NZD 100.00', $completed->getTextBody());
        $this->assertStringContainsString(now()->toFormattedDateString(), $completed->getTextBody());
        $this->assertStringNotContainsString('QA-REFUND-OUT', $completed->getTextBody());
        $this->assertDatabaseCount('case_refund_client_emails', 2);
        $this->assertSame(1, $dev->notifications()->where('type', CaseRefundRequested::class)->count());
        $this->assertDatabaseCount('case_payment_refunds', 1);
    }
}
