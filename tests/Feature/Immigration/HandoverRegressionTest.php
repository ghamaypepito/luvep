<?php

namespace Tests\Feature\Immigration;

use App\Models\CaseFinancePayment;
use App\Models\Agreement;
use App\Models\CaseFinancial;
use App\Models\FinanceReceivable;
use App\Models\InstallmentPlan;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use App\Models\VisaType;
use App\Services\Immigration\InstallmentPlanService;
use App\Services\Immigration\VisaApplicationService;
use App\Services\EmailAutomationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HandoverRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function lead(): Lead
    {
        return Lead::create(['first_name' => 'Test', 'last_name' => 'Client', 'is_immigration_case' => true, 'immigration_stage' => 'Approved Visa']);
    }

    private function plan(Lead $lead): InstallmentPlan
    {
        config(['immigration.installments.plan_presets' => [3 => 1]]);
        $service = app(InstallmentPlanService::class);
        return $service->activate($service->draft($lead, ['total_amount' => 5000, 'inz_fee' => 1000, 'plan_months' => 3, 'deposit_percent' => 25]));
    }

    public function test_staff_can_start_the_next_visa_from_the_case_profile(): void
    {
        $lead = $this->lead();
        $staff = User::factory()->create(['role' => 'immigration', 'is_active' => true]);
        $this->actingAs($staff)->post("/portal/immigration/cases/{$lead->id}/next-visa", ['visa_label' => 'Work Visa'])->assertRedirect();
        $this->assertDatabaseCount('visa_applications', 2);
    }

    public function test_staff_can_start_a_linked_application_after_a_decline(): void
    {
        $lead = $this->lead();
        $lead->update(['immigration_stage' => 'Decline Visa']);
        $staff = User::factory()->create(['role' => 'immigration', 'is_active' => true]);
        $visas = app(VisaApplicationService::class);
        $url = "/portal/immigration/cases/{$lead->id}/next-visa";

        $this->assertTrue($visas->chainData($lead)['can_start_next']);
        $this->actingAs($staff)->post($url, ['visa_label' => 'Work Visa'])->assertRedirect();

        $this->assertSame('Decline Visa', $lead->fresh()->immigration_stage);
        $this->assertDatabaseHas('visa_applications', [
            'lead_id' => $lead->id, 'status' => 'closed', 'outcome' => 'Decline Visa', 'closed_by' => $staff->id,
        ]);
        $this->assertDatabaseHas('visa_applications', [
            'root_lead_id' => $lead->id, 'previous_lead_id' => $lead->id, 'sequence' => 2, 'status' => 'active',
        ]);
        $this->assertFalse($visas->chainData($lead->fresh())['can_start_next']);
        $this->post($url, ['visa_label' => 'Work Visa'])->assertUnprocessable();
        $this->assertDatabaseCount('visa_applications', 2);
    }

    public function test_a_lodged_case_can_add_a_visa_and_each_case_keeps_its_own_status_details_and_documents(): void
    {
        $this->withoutVite();
        $disk = Storage::fake('local');
        $lead = $this->lead();
        $lead->update(['immigration_stage' => 'Visa Lodged', 'inz_visa_type' => 'First Visa',
            'email' => 'synthetic@example.test', 'phone' => '0211234567', 'middle_name' => 'Sample',
            'inz_lodged_at' => '2026-11-20']);
        $visa = VisaType::create(['name' => 'Second Visa', 'code' => 'sample-second',
            'checklist_items' => [['key' => 'identity.sample', 'label' => 'Identity evidence']]]);
        $sourceDoc = null;
        foreach (['identity.sample', 'first-visa-only'] as $key) {
            $path = "lead-documents/{$lead->id}/{$key}.pdf";
            $disk->put($path, 'Synthetic test document');
            $doc = LeadDocument::create(['lead_id' => $lead->id, 'original_name' => "$key.pdf", 'file_path' => $path,
                'status' => LeadDocument::STATUS_APPROVED, 'checklist_key' => $key, 'source' => LeadDocument::SOURCE_UPLOAD]);
            if ($key === 'identity.sample') {
                $sourceDoc = $doc;
            }
        }

        $manager = User::factory()->create(['role' => 'immigration_manager']);
        $first = "/portal/immigration/cases/{$lead->id}";
        $this->actingAs($manager)->get($first.'/profile')->assertOk()->assertInertia(fn ($page) => $page
            ->where('visaChain.can_start_next', true)->where('visaChain.latest_sequence', 1));
        $this->post($first.'/next-visa', ['visa_type_id' => $visa->id, 'expected_latest_sequence' => 1])
            ->assertRedirect()->assertSessionHasNoErrors();
        $next = Lead::where('id', '!=', $lead->id)->sole();
        $second = "/portal/immigration/cases/{$next->id}";

        $this->assertSame('First Visa', $lead->fresh()->inz_visa_type);
        $this->assertSame('2026-11-20', $lead->fresh()->inz_lodged_at->toDateString());
        $this->assertSame('Visa Lodged', $lead->fresh()->immigration_stage);
        $this->assertSame('For Assessment', $next->immigration_stage);
        $this->assertSame('Second Visa', $next->inz_visa_type);
        $this->assertSame('Sample', $next->middle_name);
        $this->assertNull($next->inz_lodged_at);
        $copy = LeadDocument::where('lead_id', $next->id)->sole();
        $this->assertSame('identity.sample', $copy->checklist_key);
        $this->assertNotSame($sourceDoc->file_path, $copy->file_path);
        $this->assertSame($disk->get($sourceDoc->file_path), $disk->get($copy->file_path));
        $this->assertSame(LeadDocument::STATUS_SUBMITTED, $copy->status);
        $this->assertSame(LeadDocument::STATUS_APPROVED, $sourceDoc->fresh()->status);
        $this->assertSame(2, LeadDocument::where('lead_id', $lead->id)->count());

        $this->get($first.'/profile')->assertOk()->assertInertia(fn ($page) => $page
            ->where('visaChain.closed', false)->where('visaChain.chain.1.lead_id', $next->id));
        $this->get($second.'/profile')->assertOk()->assertInertia(fn ($page) => $page
            ->where('visaChain.sequence', 2)->where('visaChain.chain.0.lead_id', $lead->id));
        $this->post($first.'/personal', ['first_name' => $lead->first_name, 'email' => $lead->email, 'phone' => '0217654321'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('0217654321', $lead->fresh()->phone);
        $this->assertSame('0211234567', $next->fresh()->phone);
    }

    public function test_a_case_still_in_assessment_can_start_another_visa(): void
    {
        $lead = $this->lead();
        $lead->update(['immigration_stage' => 'For Assessment']);
        $new = app(VisaApplicationService::class)->startNextVisa($lead, 'Work Visa', null, null);
        $this->assertSame('For Assessment', $new->immigration_stage);
        $this->assertDatabaseCount('visa_applications', 2);
    }

    public function test_stale_request_cannot_duplicate_a_visa_and_a_fresh_request_can_append_from_an_earlier_case(): void
    {
        $lead = $this->lead();
        $lead->update(['immigration_stage' => 'Visa Lodged']);
        $staff = User::factory()->create(['role' => 'immigration']);
        $url = "/portal/immigration/cases/{$lead->id}/next-visa";
        $payload = ['visa_label' => 'Work Visa', 'expected_latest_sequence' => 1];
        $this->actingAs($staff)->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('expected_latest_sequence');
        $this->assertDatabaseCount('visa_applications', 2);
        $second = Lead::where('id', '!=', $lead->id)->sole();
        $this->post($url, ['visa_label' => 'Student Visa', 'expected_latest_sequence' => 2])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('visa_applications', [
            'root_lead_id' => $lead->id, 'previous_lead_id' => $second->id, 'sequence' => 3, 'status' => 'active',
        ]);
        $this->assertDatabaseCount('visa_applications', 3);
    }

    public function test_next_visa_preserves_the_referring_agent_and_case_assignment(): void
    {
        $lead = $this->lead();
        $agent = User::factory()->create(['role' => 'agent']);
        $staff = User::factory()->create(['role' => 'immigration']);
        $lead->update(['agent_id' => $agent->id, 'assigned_to' => $staff->id]);
        $new = app(VisaApplicationService::class)->startNextVisa($lead, 'Work Visa', null, $staff);
        $this->assertEquals($agent->id, $new->agent_id);
        $this->assertEquals($staff->id, $new->assigned_to);
        $this->assertSame('For Assessment', $new->immigration_stage);
    }

    public function test_disabled_onboarding_email_is_not_marked_as_sent(): void
    {
        $agreement = Agreement::create([
            'lead_id' => $this->lead()->id,
            'generated_by_user_id' => User::factory()->create()->id,
            'title' => 'Test', 'content_rendered' => 'Test',
            'status' => 'sent', 'sent_at' => now()->subDays(10),
        ]);
        $this->mock(EmailAutomationService::class)->shouldReceive('fireAnyRecipient')->once()->andReturn(false);
        $this->artisan('immigration:onboarding-reminders')->assertSuccessful();
        $this->assertNull($agreement->fresh()->sign_reminded_at);
    }

    public function test_staff_only_onboarding_reminder_is_queued_once(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $manager = User::factory()->create(['role' => 'immigration_manager']);
        $lead = $this->lead();
        $agreement = Agreement::create([
            'lead_id' => $lead->id, 'generated_by_user_id' => $manager->id,
            'title' => 'Test', 'content_rendered' => 'Test',
            'status' => 'sent', 'sent_at' => now()->subDays(10),
        ]);
        \App\Models\MessageTemplate::create([
            'key' => 'reminder_test', 'department' => 'immigration', 'name' => 'Reminder',
            'channels' => ['email'], 'email_subject' => 'Reminder', 'email_body' => 'Test', 'is_active' => true,
        ]);
        \App\Models\EmailAutomationMessage::create([
            'event_key' => 'immigration.engagement.reminder', 'recipient' => 'manager',
            'template_key' => 'reminder_test', 'channel' => 'email', 'enabled' => true, 'sort_order' => 0,
        ]);
        // Existing callers still use fire() to detect client delivery only.
        $this->assertFalse(app(EmailAutomationService::class)->fire('immigration.engagement.reminder', $lead));
        \Illuminate\Support\Facades\Mail::fake();
        $this->artisan('immigration:onboarding-reminders')->assertSuccessful();
        $this->artisan('immigration:onboarding-reminders')->assertSuccessful();
        \Illuminate\Support\Facades\Mail::assertQueued(\App\Mail\TemplatedMessage::class, 1);
        $this->assertNotNull($agreement->fresh()->sign_reminded_at);
    }

    public function test_payment_retry_does_not_duplicate_either_ledger(): void
    {
        $lead = $this->lead();
        $plan = $this->plan($lead);
        $deposit = $plan->installments()->first();
        $stale = $deposit->fresh();
        $service = app(InstallmentPlanService::class);
        $first = $service->recordPayment($deposit);
        $retry = $service->recordPayment($stale);
        $this->assertSame($first->id, $retry->id);
        $this->assertDatabaseCount('case_finance_payments', 1);
        $this->assertDatabaseCount('finance_payments', 1);
    }

    public function test_deleting_a_receipt_reopens_its_installment_and_completed_plan(): void
    {
        $plan = $this->plan($this->lead());
        $service = app(InstallmentPlanService::class);
        $installments = $plan->installments()->get();
        foreach ($installments as $installment) {
            $service->recordPayment($installment);
        }
        $this->assertSame('completed', $plan->fresh()->status);
        $installments[0]->fresh()->financePayment->delete();
        $this->assertSame('due', $installments[0]->fresh()->status);
        $this->assertNull($installments[0]->fresh()->finance_payment_id);
        $this->assertSame('active', $plan->fresh()->status);
        $this->assertDatabaseCount('finance_payments', 1);
    }

    public function test_first_finance_sync_includes_historical_case_receipts(): void
    {
        $lead = $this->lead();
        $financial = CaseFinancial::withoutEvents(fn () => CaseFinancial::create(['lead_id' => $lead->id, 'service_fee_chargeable' => 3000, 'inz_fee' => 0, 'currency' => 'NZD']));
        CaseFinancePayment::withoutEvents(fn () => CaseFinancePayment::create(['lead_id' => $lead->id, 'amount' => 1200, 'paid_at' => now()]));
        $financial->save();
        $financial->save();
        $ar = FinanceReceivable::where('lead_id', $lead->id)->firstOrFail();
        $this->assertEquals(1200, $ar->amount_paid);
        $this->assertSame(1, $ar->payments()->count());
    }

    public function test_clearing_case_fees_clears_the_linked_receivable(): void
    {
        $lead = $this->lead();
        $financial = CaseFinancial::create(['lead_id' => $lead->id, 'service_fee_chargeable' => 3000, 'inz_fee' => 0, 'currency' => 'NZD']);
        $financial->update(['service_fee_chargeable' => 0]);
        $this->assertEquals(0, FinanceReceivable::where('lead_id', $lead->id)->firstOrFail()->amount);
    }
}
