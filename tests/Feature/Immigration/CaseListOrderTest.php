<?php

namespace Tests\Feature\Immigration;

use App\Models\CaseDependent;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use App\Models\VisaType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    public function test_list_batches_linked_names_and_keeps_document_counts_separate_from_progress(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'immigration_manager']));
        VisaType::create([
            'name' => 'Test Visa', 'code' => 'LISTTEST', 'category' => 'work',
            'checklist_items' => [['key' => 'id'], ['key' => 'id'], ['key' => 'address'], ['key' => 'proof']],
        ]);
        $lead = Lead::create([
            'first_name' => 'Test', 'last_name' => 'Principal', 'is_immigration_case' => true,
            'inz_visa_type' => 'Test Visa', 'passport_number' => 'TEST-42',
        ]);
        foreach ([['Approved', 'id'], ['Submitted', 'id'], ['UnderReview', 'address'], ['Rejected', 'proof'], ['Approved', null]] as [$status, $key]) {
            LeadDocument::create([
                'lead_id' => $lead->id, 'original_name' => 'Test.pdf', 'file_path' => 'test/file.pdf',
                'size' => 10, 'mime' => 'application/pdf', 'status' => $status, 'checklist_key' => $key,
            ]);
        }
        $load = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $cases = $this->get('/portal/immigration/cases')->assertOk()->viewData('page')['props']['cases'];
            DB::disableQueryLog();
            $queries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'leads'));

            return [collect($cases)->keyBy('id'), $queries->count()];
        };
        foreach (range(1, 6) as $i) {
            $child = Lead::create(['first_name' => 'Linked', 'last_name' => 'Child'.$i, 'is_immigration_case' => true]);
            CaseDependent::create([
                'lead_id' => $lead->id, 'linked_lead_id' => $child->id, 'relationship' => 'child',
                'first_name' => '', 'family_name' => '',
            ]);
            if ($i === 1) {
                [, $baseline] = $load();
            }
        }
        [$cases, $queries] = $load();
        $this->assertLessThanOrEqual($baseline, $queries);
        $row = $cases[$lead->id];
        $this->assertSame('TEST-42', $row['passport_number']);
        $this->assertCount(6, $row['dependents']);
        $this->assertContains('Linked Child6', array_column($row['dependents'], 'full_name'));
        $this->assertSame($lead->id, $cases[$child->id]['tied_to']['id']);
        $this->assertSame(5, $row['docs_total']);
        $this->assertSame(2, $row['docs_approved']);
        $this->assertSame(2, $row['docs_pending']);
        $this->assertSame(1, $row['docs_rejected']);
        $this->assertSame(3, $row['checklist_total']);
        $this->assertSame(2, $row['checklist_submitted']);
    }
}
