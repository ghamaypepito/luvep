<?php

namespace Tests\Feature\Immigration;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CaseListOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_case_list_includes_older_rows_beyond_the_previous_cutoff(): void
    {
        $oldest = Lead::create([
            'first_name' => 'Oldest', 'last_name' => 'Test Case',
            'is_immigration_case' => true, 'immigration_stage' => 'For Assessment',
        ]);
        Lead::whereKey($oldest->id)->update([
            'last_activity_at' => '2025-01-01 00:00:00',
        ]);
        $other = [
            'first_name' => 'Newer', 'last_name' => 'Test Case', 'is_immigration_case' => true,
            'immigration_stage' => 'For Agreement & Invoice', 'updated_at' => '2026-01-01 00:00:00',
        ];
        for ($batch = 0; $batch < 8; $batch++) {
            Lead::insert(array_fill(0, 250, $other));
        }

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get('/portal/immigration/cases')
            ->assertInertia(fn (Assert $page) => $page->component('portal/immigration/Cases')
                ->where('total', 2001)->where('loaded', 2001)->has('cases', 2001)
                ->where('cases.2000.id', $oldest->id)
                ->where('cases', fn ($cases) => $cases->contains('id', $oldest->id)
                    && $cases->pluck('id')->unique()->count() === 2001)
                ->where('stages', fn ($stages) => $stages->take(6)->all() === [
                    'For Assessment', 'Endorsed', 'For Agreement & Invoice',
                    'Agreement Sent', 'Agreement Signed', 'Invoice Paid',
                ])
            );
    }
}
