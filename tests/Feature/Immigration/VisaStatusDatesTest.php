<?php

namespace Tests\Feature\Immigration;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class VisaStatusDatesTest extends TestCase
{
    use RefreshDatabase;

    private function application(string $visa, string $stage = 'For Assessment', array $history = []): Lead
    {
        return Lead::create([
            'first_name' => 'Synthetic', 'last_name' => 'Applicant', 'is_immigration_case' => true,
            'inz_visa_type' => $visa, 'immigration_stage' => $stage, 'stage_history' => $history ?: null,
        ]);
    }

    public function test_personal_tab_saves_approval_and_expiry_without_contact_details(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-05T01:00:00Z'));
        $case = $this->application('Visa 1', 'Approved Visa', [
            ['department' => 'immigration', 'stage' => 'Approved Visa', 'at' => '2026-12-05T00:00:00Z', 'effective_on' => '2026-12-04'],
        ]);
        $url = "/portal/immigration/cases/{$case->id}";
        $this->actingAs(User::factory()->create(['role' => 'immigration_manager']))
            ->get($url.'/profile')->assertOk()
            ->assertInertia(fn ($page) => $page->where('visaDecisionDates.effective_on', '2026-12-04'));

        $this->patch($url.'/decision-dates', [
            'stage' => 'Approved Visa', 'effective_on' => '2026-12-02', 'expiry_on' => '2026-12-01',
        ])->assertSessionHasErrors('expiry_on');
        $this->assertNull($case->fresh()->visa_expiry_on);
        $this->assertSame('2026-12-04', $case->fresh()->stage_history[0]['effective_on']);

        $this->patch($url.'/decision-dates', [
            'stage' => 'Approved Visa', 'effective_on' => '2026-12-02', 'expiry_on' => '2027-12-02',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($url.'/profile')->assertInertia(fn ($page) => $page
            ->where('visaDecisionDates.stage', 'Approved Visa')
            ->where('visaDecisionDates.effective_on', '2026-12-02')
            ->where('visaDecisionDates.expiry_on', '2027-12-02'));
        $this->assertNull($case->fresh()->email);
        $this->assertSame('2026-12-05T00:00:00Z', $case->fresh()->stage_history[0]['at']);
        $this->get('/portal/immigration/reports?preset=custom&from=2026-12-02&to=2026-12-02')
            ->assertInertia(fn ($page) => $page->where('activity.visas_approved', 1));
    }

    public function test_decline_date_works_on_older_cases_and_rejects_stale_or_unrelated_edits(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-05T01:00:00Z'));
        $case = $this->application('Visa 2', 'Decline Visa');
        $url = "/portal/immigration/cases/{$case->id}";
        $this->actingAs(User::factory()->create(['role' => 'immigration_manager']))
            ->get($url.'/profile')->assertInertia(fn ($page) => $page
                ->where('visaDecisionDates.stage', 'Decline Visa')
                ->where('visaDecisionDates.effective_on', null));

        $this->patch($url.'/decision-dates', [
            'stage' => 'Approved Visa', 'effective_on' => '2026-12-01',
        ])->assertSessionHasErrors('stage');
        $this->patch($url.'/decision-dates', [
            'stage' => 'Decline Visa', 'effective_on' => '2026-12-01', 'expiry_on' => '2027-01-01',
        ])->assertSessionHasErrors('expiry_on');
        $this->patch($url.'/decision-dates', [
            'stage' => 'Decline Visa', 'effective_on' => '2026-12-06',
        ])->assertSessionHasErrors('effective_on');
        $this->assertNull($case->fresh()->stage_history);

        $this->patch($url.'/decision-dates', [
            'stage' => 'Decline Visa', 'effective_on' => '2026-12-01',
        ])->assertSessionHasNoErrors();
        $this->assertSame('2026-12-01', $case->fresh()->stage_history[0]['effective_on']);
        $this->get('/portal/immigration/reports?preset=custom&from=2026-12-01&to=2026-12-01')
            ->assertInertia(fn ($page) => $page->has('outcomes.declined', 1));

        $pending = $this->application('Visa 3', 'Visa Lodged');
        $this->get("/portal/immigration/cases/{$pending->id}/profile")
            ->assertInertia(fn ($page) => $page->where('visaDecisionDates', null));
        $this->actingAs(User::factory()->create(['role' => 'education']))
            ->patch($url.'/decision-dates', ['stage' => 'Decline Visa', 'effective_on' => null])->assertForbidden();
    }

    public function test_late_approval_uses_the_effective_date_for_the_report_and_keeps_the_entry_timestamp(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-05T01:00:00Z'));
        $first = $this->application('Visa 1', 'Visa Lodged');
        $second = $this->application('Visa 2');
        $manager = User::factory()->create(['role' => 'immigration_manager']);
        $url = "/portal/immigration/cases/{$first->id}";
        $this->actingAs($manager)->post($url.'/outcome', [
            'stage' => 'Approved Visa', 'effective_on' => '2026-12-02', 'notify' => false,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $event = $first->fresh()->stage_history[0];
        $this->assertSame('2026-12-02', $event['effective_on']);
        $this->assertSame('2026-12-05', Carbon::parse($event['at'])->toDateString());
        $this->assertSame($manager->id, $event['by_id']);
        $this->assertNull($second->fresh()->stage_history);
        $this->assertSame('For Assessment', $second->fresh()->immigration_stage);

        $this->get('/portal/immigration/reports?preset=custom&from=2026-12-02&to=2026-12-02')->assertOk()
            ->assertInertia(fn ($page) => $page->has('outcomes.approved', 1)->where('activity.visas_approved', 1)
                ->where('visaStatusDates.0.id', $first->id)->where('visaStatusDates.0.visa', 'Visa 1')
                ->where('visaStatusDates.0.date', '2026-12-01T11:00:00+00:00')
                ->where('visaStatusDates.0.recorded_at', '2026-12-05T01:00:00+00:00'));
        $this->get('/portal/immigration/reports?preset=custom&from=2026-12-05&to=2026-12-05')->assertOk()
            ->assertInertia(fn ($page) => $page->has('outcomes.approved', 0)->where('activity.visas_approved', 0));
    }

    public function test_corrections_and_other_inz_statuses_preserve_history_and_reject_future_dates(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-05T01:00:00Z'));
        $case = $this->application('Visa 1', 'Visa Lodged', [
            ['department' => 'education', 'stage' => 'Endorsed', 'at' => '2026-12-04T21:00:00Z'],
            ['department' => 'immigration', 'stage' => 'Visa Lodged', 'at' => '2026-12-05T00:00:00Z'],
        ]);
        $manager = User::factory()->create(['role' => 'immigration_manager']);
        $url = "/portal/immigration/cases/{$case->id}/visa-progress/status";

        $this->actingAs($manager)->post($url, ['stage_event_index' => 0, 'effective_on' => '2026-12-01'])
            ->assertSessionHasErrors('effective_on');
        $this->post($url, ['stage_event_index' => 1, 'effective_on' => '2026-12-06'])
            ->assertSessionHasErrors('effective_on');
        foreach (['2026-12-01', '2026-12-02', '2026-12-02'] as $date) {
            $this->post($url, ['stage_event_index' => 1, 'effective_on' => $date])->assertSessionHasNoErrors();
        }
        foreach (['Under Processing', 'Additional checks'] as $status) {
            $this->post($url, ['application_status' => $status, 'effective_on' => '2026-12-03'])->assertSessionHasNoErrors();
        }

        $case->refresh();
        $this->assertSame('2026-12-05T00:00:00Z', $case->stage_history[1]['at']);
        $this->assertSame('2026-12-02', $case->stage_history[1]['effective_on']);
        $this->assertSame(['2026-12-01', '2026-12-02'], array_column($case->stage_history[1]['effective_date_history'], 'date'));
        $this->assertSame(['Under Processing', 'Additional checks'], array_column($case->visa_progress['application_status_history'], 'status'));
        $this->assertSame('Visa Lodged', $case->immigration_stage);
        $this->get('/portal/immigration/reports?preset=custom&from=2026-12-02&to=2026-12-03')->assertOk()
            ->assertInertia(fn ($page) => $page->where('activity.apps_lodged', 1)->has('visaStatusDates', 3));

        $this->actingAs(User::factory()->create(['role' => 'lead', 'portal_access' => ['immigration']]))
            ->post($url, ['application_status' => 'Other', 'effective_on' => '2026-12-03'])->assertForbidden();
    }

    public function test_dating_a_restored_decision_moves_the_original_result_without_counting_it_twice(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-05T01:00:00Z'));
        $case = $this->application('Visa 1', 'Decline Visa', [
            ['department' => 'immigration', 'stage' => 'Decline Visa', 'at' => '2026-12-03T00:00:00Z'],
            ['department' => 'immigration', 'stage' => null, 'at' => '2026-12-03T23:00:00Z'],
            ['department' => 'immigration', 'stage' => 'Decline Visa', 'at' => '2026-12-04T00:00:00Z'],
        ]);
        $this->actingAs(User::factory()->create(['role' => 'immigration_manager']))
            ->post("/portal/immigration/cases/{$case->id}/visa-progress/status", [
                'stage_event_index' => 2, 'effective_on' => '2026-12-02',
            ])->assertSessionHasNoErrors();
        $this->get('/portal/immigration/reports?preset=custom&from=2026-12-02&to=2026-12-02')->assertOk()
            ->assertInertia(fn ($page) => $page->has('outcomes.declined', 1)->has('visaStatusDates', 1)
                ->where('visaStatusDates.0.recorded_at', '2026-12-03T00:00:00+00:00'));
        $this->get('/portal/immigration/reports?preset=custom&from=2026-12-03&to=2026-12-05')->assertOk()
            ->assertInertia(fn ($page) => $page->has('outcomes.declined', 0));
    }
}
