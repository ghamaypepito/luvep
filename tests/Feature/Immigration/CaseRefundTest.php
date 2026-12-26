<?php

namespace Tests\Feature\Immigration;

use App\Models\CaseFinancePayment;
use App\Models\CasePaymentRefund;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use App\Services\PaymentProofService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CaseRefundTest extends TestCase
{
    use RefreshDatabase;

    private Lead $lead;

    private LeadDocument $invoice;

    private CaseFinancePayment $receipt;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Mail::fake();
        $this->actingAs(User::factory()->create(['role' => 'finance']));
        $this->lead = Lead::create([
            'first_name' => 'Synthetic', 'last_name' => 'Refund', 'email' => 'refund@example.test',
            'is_immigration_case' => true, 'immigration_stage' => 'For Agreement & Invoice',
        ]);
        $this->invoice = LeadDocument::create([
            'lead_id' => $this->lead->id, 'original_name' => 'synthetic-invoice.pdf', 'file_path' => 'synthetic/invoice.pdf',
            'mime' => 'application/pdf', 'size' => 100, 'source' => 'generated', 'source_variant' => 'invoice',
            'status' => 'Approved', 'invoice_total' => 1000, 'invoice_number' => 'INV-SYNTHETIC',
            'notes' => ['engagement_currency' => 'NZD'],
        ]);
        $this->receipt = $this->invoice->invoicePayments()->create([
            'lead_id' => $this->lead->id, 'amount' => 1000, 'paid_at' => now()->subDay()->toDateString(),
            'reference' => 'ORIGINAL-RECEIPT', 'currency' => 'NZD', 'finance_verified' => true,
        ]);
    }

    private function endpoint(): string
    {
        return "/clients/{$this->lead->id}/payment-refunds";
    }

    private function requestData(string $amount): array
    {
        return [
            'invoice_id' => $this->invoice->id, 'receipt' => 'case:'.$this->receipt->id,
            'currency' => 'NZD', 'amount' => $amount, 'request_key' => (string) Str::uuid(),
            'reason' => 'Synthetic withdrawal',
        ];
    }

    private function assertSummary(string $status, float $refunded): void
    {
        $summary = app(PaymentProofService::class)->casePaymentSummary()->sole();
        $this->assertSame($status, $summary['status']);
        $this->assertSame(1000.0, $summary['amount_paid']);
        $this->assertSame($refunded, $summary['amount_refunded']);
        $this->assertSame(1000.0 - $refunded, $summary['net_retained']);
        $this->assertSame(0.0, $summary['balance']);
    }

    public function test_pending_partial_and_full_refunds_keep_the_original_receipt(): void
    {
        $original = $this->receipt->refresh()->getRawOriginal();
        $this->getJson($this->endpoint().'?currency=NZD')->assertOk()->assertJsonPath('receipts.0.amount', 1000);

        $partial = $this->requestData('250.00');
        $first = $this->postJson($this->endpoint(), $partial)->assertCreated()->json('id');
        $this->postJson($this->endpoint(), $partial)->assertCreated()->assertJsonPath('id', $first);
        $this->assertSummary('refund_awaiting_approval', 0.0);
        $this->postJson($this->endpoint(), $this->requestData('750.01'))->assertUnprocessable()->assertJsonValidationErrors('amount');
        $finance = auth()->user();
        $dev = User::factory()->create(['role' => 'super_admin', 'email' => config('refund_notifications.to')]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->get('/admin/refund-requests')->assertForbidden();
        $this->post("/admin/refund-requests/$first/approve")->assertForbidden();

        $date = now()->toDateString();
        $transfer = ['refunded_on' => $date, 'transfer_reference' => 'OUTBOUND-1'];
        $this->postJson($this->endpoint()."/$first/complete", $transfer)->assertUnprocessable()->assertJsonValidationErrors('refund');
        $this->actingAs($dev)->get("/admin/refund-requests?refund=$first")->assertOk();
        $this->post("/admin/refund-requests/$first/approve")->assertRedirect("/admin/refund-requests?refund=$first");
        $this->post("/admin/refund-requests/$first/approve")->assertRedirect();
        $this->assertDatabaseHas('case_payment_refunds', ['id' => $first, 'requested_by' => $finance->id, 'approved_by' => $dev->id]);
        $this->assertSummary('refund_pending', 0.0);
        $this->actingAs($finance)->postJson($this->endpoint()."/$first/complete", $transfer)->assertNoContent();
        $this->postJson($this->endpoint()."/$first/complete", $transfer)->assertNoContent();
        $this->assertSummary('partially_refunded', 250.0);

        $second = $this->postJson($this->endpoint(), $this->requestData('750.00'))->assertCreated()->json('id');
        $this->actingAs($admin)->post("/admin/refund-requests/$second/approve")->assertRedirect();
        $this->assertDatabaseHas('case_payment_refunds', ['id' => $second, 'approved_by' => $admin->id]);
        $this->actingAs($finance)->postJson($this->endpoint()."/$second/complete", $transfer)->assertUnprocessable()->assertJsonValidationErrors('transfer_reference');
        $this->post($this->endpoint()."/$second/complete", [
            'refunded_on' => $date, 'proof' => UploadedFile::fake()->create('refund.pdf', 1, 'application/pdf'),
        ])->assertNoContent();
        $this->assertSummary('refunded', 1000.0);

        $this->get($this->endpoint()."/$second/proof")->assertOk()->assertDownload();
        $this->assertSame($original, $this->receipt->fresh()->getRawOriginal());
        $this->assertSame('Approved', $this->invoice->fresh()->status);
        $this->assertSame('For Agreement & Invoice', $this->lead->fresh()->immigration_stage);
        $this->assertDatabaseCount('case_finance_payments', 1);
        $this->assertDatabaseCount('case_payment_refunds', 2);
        $this->assertDatabaseHas('activity_logs', ['action' => 'case_refund.approved', 'entity_id' => $first]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'case_refund.completed', 'entity_id' => $second]);
        Mail::assertNothingOutgoing();
    }

    public function test_decline_releases_the_reserved_amount_and_preserves_decision_history(): void
    {
        $finance = auth()->user();
        $first = $this->postJson($this->endpoint(), $this->requestData('1000.00'))->assertCreated()->json('id');
        $this->postJson("/admin/refund-requests/$first/decline", ['reason' => 'Receipt report needs review.'])->assertForbidden();

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson("/admin/refund-requests/$first/decline", ['reason' => ''])->assertUnprocessable();
        $this->post("/admin/refund-requests/$first/decline", ['reason' => 'Receipt report needs review.'])->assertRedirect();
        $this->post("/admin/refund-requests/$first/decline", ['reason' => 'Receipt report needs review.'])->assertRedirect();

        $this->assertDatabaseHas('case_payment_refunds', [
            'id' => $first, 'status' => 'declined', 'declined_by' => $admin->id, 'decline_reason' => 'Receipt report needs review.',
        ]);
        $this->assertDatabaseHas('activity_logs', ['entity_id' => $first, 'action' => 'case_refund.declined']);
        $this->assertDatabaseCount('case_refund_client_emails', 0);
        $this->assertSummary('paid', 0.0);
        $this->actingAs($finance)->postJson($this->endpoint(), $this->requestData('1000.00'))->assertCreated();
    }

    public function test_legacy_pending_refund_can_complete_without_reapproval(): void
    {
        $id = $this->postJson($this->endpoint(), $this->requestData('100.00'))->assertCreated()->json('id');
        CasePaymentRefund::findOrFail($id)->update(['requested_by' => null, 'status' => 'pending', 'approved_by' => auth()->id()]);
        $this->postJson($this->endpoint()."/$id/complete", [
            'refunded_on' => now()->toDateString(), 'transfer_reference' => 'LEGACY-TRANSFER',
        ])->assertNoContent();

        $this->assertDatabaseCount('case_refund_client_emails', 1);
        $this->assertDatabaseHas('case_refund_client_emails', ['case_payment_refund_id' => $id, 'event' => 'completed']);
    }

    public function test_proof_review_and_unauthorized_roles_cannot_approve_refunds(): void
    {
        $unverified = $this->invoice->invoicePayments()->create([
            'lead_id' => $this->lead->id, 'amount' => 500, 'reference' => 'NOT-VERIFIED', 'currency' => 'NZD',
            'paid_at' => now()->subDay()->toDateString(),
        ]);
        $this->postJson($this->endpoint(), array_replace($this->requestData('1'), [
            'receipt' => 'case:'.$unverified->id,
        ]))->assertUnprocessable()->assertJsonValidationErrors('receipt');
        $this->postJson($this->endpoint(), array_replace($this->requestData('1'), [
            'currency' => 'AED',
        ]))->assertUnprocessable()->assertJsonValidationErrors('receipt');
        $this->actingAs(User::factory()->create(['role' => 'immigration']));
        $this->getJson($this->endpoint().'?currency=NZD')->assertForbidden();
        $this->postJson($this->endpoint(), $this->requestData('1'))->assertForbidden();
    }
}
