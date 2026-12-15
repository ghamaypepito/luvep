<?php

namespace Tests\Feature\Immigration;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DashboardVisaStatisticsTest extends TestCase
{
    use RefreshDatabase;

    private function application(string $stage, ?string $lodgedOn, array $history = []): Lead
    {
        // Include legacy cases whose stages were recorded without a lodgement date.
        return Lead::withoutEvents(fn () => Lead::create([
            'first_name' => 'Statistics', 'last_name' => 'Example',
            'is_immigration_case' => true, 'immigration_stage' => $stage,
            'inz_lodged_at' => $lodgedOn, 'stage_history' => $history ?: null,
        ]));
    }

    private function decision(string $stage, ?string $effectiveOn, bool $intake = false): array
    {
        return [
            'department' => 'immigration', 'stage' => $stage,
            'at' => '2026-12-14T15:00:00Z', 'effective_on' => $effectiveOn, 'pathway_intake' => $intake,
        ];
    }

    public function test_dashboard_counts_each_application_by_its_saved_dates(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-14T15:30:00Z'));
        $this->application('Approved Visa', '2025-01-31', [
            $this->decision('Approved Visa', '2025-10-04'),
            $this->decision('Approved Visa', '2026-11-01'),
            $this->decision('Approved Visa', '2026-12-14', intake: true),
        ]);
        $this->application('Decline Visa', '2024-06-01', [
            $this->decision('Decline Visa', '2024-06-30'),
        ]);
        $this->application('Visa Lodged', '2026-11-30');
        $this->application('Visa Lodged', null, [$this->decision('Visa Lodged', '2026-11-20')]);
        $this->application('Approved Visa', '2026-12-01', [$this->decision('Approved Visa', null)]);
        $this->application('Decline Visa', null, [$this->decision('Decline Visa', '2026-12-01')]);
        $deleted = $this->application('Visa Lodged', '2026-11-01');
        $deleted->delete();

        Lead::create([
            'first_name' => 'Non-immigration', 'last_name' => 'Example', 'inz_lodged_at' => '2026-11-04',
        ]);

        $this->actingAs(User::factory()->create(['role' => 'immigration_manager']))
            ->get('/portal/immigration/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('portal/immigration/Dashboard')
                ->where('visa_statistics.defaultYear', 2026)
                ->where('visa_statistics.defaultMonth', 12)
                ->has('visa_statistics.years', 3)
                ->where('visa_statistics.years.2024.total', ['lodged' => 1, 'approved' => 0, 'declined' => 1])
                ->where('visa_statistics.years.2024.months.6', ['lodged' => 1, 'approved' => 0, 'declined' => 1])
                ->where('visa_statistics.years.2025.total', ['lodged' => 1, 'approved' => 0, 'declined' => 0])
                ->where('visa_statistics.years.2025.months.1', ['lodged' => 1, 'approved' => 0, 'declined' => 0])
                ->where('visa_statistics.years.2026.total', ['lodged' => 2, 'approved' => 1, 'declined' => 1])
                ->where('visa_statistics.years.2026.months.11', ['lodged' => 1, 'approved' => 1, 'declined' => 0])
                ->where('visa_statistics.years.2026.months.12', ['lodged' => 1, 'approved' => 0, 'declined' => 1])
                ->where('visa_statistics.years.2026.months.10', ['lodged' => 0, 'approved' => 0, 'declined' => 0])
                ->has('tiles.active_cases')
                ->has('inz_aging'));
    }
}
