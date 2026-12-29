<?php

namespace Tests\Feature\Immigration;

use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EngagementSearchTest extends TestCase
{
    use RefreshDatabase;

    private function document(Lead $lead, string $variant = 'engagement:written_agreement', array $notes = []): LeadDocument
    {
        return LeadDocument::create([
            'lead_id' => $lead->id, 'original_name' => 'Agreement.pdf', 'file_path' => 'test/fixture.pdf',
            'mime' => 'application/pdf', 'size' => 1, 'source_variant' => $variant, 'status' => 'Submitted',
            'notes' => $notes, 'uploaded_by' => auth()->id(), 'invoice_total' => $variant === 'invoice' ? 250 : null,
        ]);
    }

    public function test_search_stays_in_engagement_and_finds_older_records_before_the_limit(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->create(['role' => 'immigration_manager']));
        $target = Lead::create(['lead_id' => 'REG-SEARCH-42', 'first_name' => 'Nova', 'middle_name' => 'Sample', 'last_name' => 'Target', 'email' => 'findme@example.test', 'phone' => '+6495550199', 'is_immigration_case' => true]);
        $this->document($target);
        $other = Lead::create(['first_name' => 'Unrelated', 'last_name' => 'Recent', 'is_immigration_case' => true]);
        $row = $this->document($other)->getAttributes();
        unset($row['id']);
        LeadDocument::insert(array_fill(0, 301, $row));
        $ordinary = Lead::create(['first_name' => 'Nova', 'last_name' => 'Target']);
        $this->document($ordinary, 'upload');
        foreach (['Nova Target', 'findme@example.test', '5550199', $target->lead_id] as $term) {
            $this->get('/portal/immigration/cases/engagement?q='.urlencode($term))->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component('portal/immigration/Engagement')->where('search', $term)->has('generated', 1)->where('generated.0.case_id', $target->id));
        }
        $this->get('/portal/immigration/cases/engagement?q=NotFound')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('generated', 0)->where('search', 'NotFound'));
        $this->get('/portal/immigration/cases/engagement')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('search', '')->has('generated', 1)->where('generated.0.case_id', $other->id));
    }

    public function test_invoice_queries_stay_bounded_and_history_stays_with_its_case_and_pack(): void
    {
        $this->withoutVite();
        $manager = User::factory()->create(['role' => 'immigration_manager']);
        $this->actingAs($manager);
        $load = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $response = $this->get('/portal/immigration/cases/engagement')->assertOk();
            DB::disableQueryLog();
            $queries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'lead_documents') || str_contains($q['query'], 'users'));

            return [$response->viewData('page')['props']['generated'], $queries->count()];
        };

        $lead = Lead::create(['first_name' => 'Test', 'last_name' => 'One', 'is_immigration_case' => true]);
        $pack = ['engagement_pack_id' => 'alpha', 'engagement_sent_at' => now()->toIso8601String(), 'engagement_signing_token' => 'test'];
        $this->document($lead, 'engagement:written_agreement', $pack);
        $currentId = $this->document($lead, 'invoice', $pack + ['invoice_revision_of' => 1])->id;
        [, $baseline] = $load();

        $this->document($lead, 'invoice', $pack + ['invoice_replaced_by' => $currentId]);
        $this->document($lead, 'invoice', $pack + ['invoice_voided_from_immigration_at' => now()->toIso8601String()]);
        $this->document($lead, 'engagement:written_agreement', ['engagement_signing_token' => 'test']);
        $this->document($lead, 'invoice');
        $this->document($lead, 'invoice', ['engagement_pack_id' => 'legacy']);
        $this->document($lead, 'engagement:written_agreement', ['engagement_pack_id' => 'beta', 'engagement_signing_token' => 'test']);
        foreach (range(1, 8) as $i) {
            $other = Lead::create(['first_name' => 'Other', 'last_name' => 'Fixture'.$i, 'is_immigration_case' => true]);
            $this->document($other, 'engagement:written_agreement', $pack);
            $this->document($other, 'invoice', $pack);
        }
        [$rows, $queries] = $load();
        $this->assertCount(11, $rows);
        $packs = collect($rows)->where('case_id', $lead->id)->keyBy('pack_id');
        $this->assertCount(1, $packs['legacy']['invoice_history']);
        $this->assertFalse($packs['beta']['has_invoice']);
        $alpha = $packs['alpha'];
        $this->assertSame($currentId, $alpha['revisable_invoice_id']);
        $this->assertEquals(250, $alpha['total_amount']);
        $this->assertSame(2, $alpha['doc_count']);
        $this->assertSame($manager->name, $alpha['documents'][1]['uploaded_by']);
        $this->assertSame([true, false, false], array_column($alpha['invoice_history'], 'voided'));
        $this->assertSame([false, true, false], array_column($alpha['invoice_history'], 'superseded'));
        $this->assertLessThanOrEqual($baseline, $queries, 'Document and uploader queries should not grow per engagement pack.');
    }

    public function test_search_validation_and_existing_role_boundary_are_retained(): void
    {
        $this->withoutVite();
        $url = '/portal/immigration/cases/engagement';
        $this->get($url.'?q=anything')->assertRedirect('/login');
        $this->actingAs(User::factory()->create(['role' => 'lead']))->get($url.'?q=anything')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'immigration_manager']))
            ->getJson($url.'?q='.str_repeat('a', 151))->assertUnprocessable()->assertJsonValidationErrors('q');
    }
}
