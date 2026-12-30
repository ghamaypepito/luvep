<?php

namespace Tests\Feature\Immigration;

use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use App\Models\VisaType;
use App\Services\Immigration\CaseChecklistService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class VisaTypesPageTest extends TestCase
{
    use RefreshDatabase;

    private function immigrationUser(): User
    {
        return User::factory()->create(['role' => 'immigration']);
    }

    public function test_visa_types_page_renders_with_no_visa_types(): void
    {
        // Edge case: an empty catalogue. The page must still return 200 and
        // hand the React component an array (so the guarded .map()/.length
        // never see undefined).
        $this->actingAs($this->immigrationUser())
            ->get('/portal/immigration/visa-types')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('portal/immigration/VisaTypes')
                ->where('visaTypes', [])
                ->has('permissions')
            );
    }

    public function test_visa_types_page_always_provides_both_props(): void
    {
        VisaType::create([
            'code'                          => 'TESTVISA',
            'name'                          => 'Test Visa',
            'category'                      => 'work',
            'consultation_price_nzd'        => 250,
            'consultation_duration_minutes' => 30,
            'estimated_minutes'             => 15,
            'icon'                          => 'Globe',
            'active'                        => true,
        ]);

        $this->actingAs($this->immigrationUser())
            ->get('/portal/immigration/visa-types')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('portal/immigration/VisaTypes')
                ->has('visaTypes', 1)
                ->has('permissions.canCreate')
                ->has('permissions.canUpdate')
                ->has('permissions.canDelete')
            );
    }

    public function test_saving_a_new_checklist_order_keeps_document_links_and_other_visas_intact(): void
    {
        $passport = ['key' => 'passport', 'label' => 'Passport', 'category' => 'Identity', 'required' => true];
        $photo = ['key' => 'photo', 'label' => 'Photo', 'category' => 'Identity', 'required' => false];
        $settings = [
            'code' => 'ORDER-TEST', 'name' => 'Checklist order test', 'category' => 'visitor',
            'consultation_price_nzd' => 250, 'consultation_duration_minutes' => 30,
            'estimated_minutes' => 15, 'icon' => 'Globe', 'active' => true,
            'checklist_items' => [$passport, $photo],
        ];
        $visa = VisaType::create($settings);
        $otherVisa = VisaType::create(array_replace($settings, ['code' => 'OTHER-TEST', 'name' => 'Other checklist']));
        $case = Lead::create([
            'first_name' => 'Test', 'last_name' => 'Applicant', 'is_immigration_case' => true,
            'inz_visa_type' => $visa->name,
        ]);
        $document = LeadDocument::create([
            'lead_id' => $case->id, 'checklist_key' => $passport['key'],
            'original_name' => 'passport.pdf', 'file_path' => 'private/passport.pdf',
            'mime' => 'application/pdf', 'size' => 120, 'source' => 'upload', 'status' => 'Submitted',
        ]);

        $additional = ['key' => 'supporting_letter', 'label' => 'Supporting letter', 'category' => 'Identity', 'required' => false];
        $reordered = [$photo, $passport, $additional];
        $this->actingAs($this->immigrationUser())
            ->post("/portal/immigration/visa-types/{$visa->id}", array_replace($settings, ['checklist_items' => $reordered]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertEquals($reordered, $visa->fresh()->checklist_items);
        $this->assertEquals([$passport, $photo], $otherVisa->fresh()->checklist_items);
        $checklist = collect(app(CaseChecklistService::class)->withStatuses($case))->keyBy('key');
        $this->assertSame($document->id, $checklist['passport']['document_id']);
        $this->assertNull($checklist['photo']['document_id']);
        $this->assertSame('not_submitted', $checklist['supporting_letter']['status']);

        $this->withoutVite()->get("/portal/immigration/cases/{$case->id}/profile?tab=documents")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('checklistGrouped.Identity.0.key', 'photo')
                ->where('checklistGrouped.Identity.1.document_id', $document->id)
                ->where('checklistGrouped.Identity.2.label', 'Supporting letter'));
    }

    public function test_checklist_helper_text_accepts_a_link_within_one_thousand_characters(): void
    {
        $url = 'https://example.test/document-guide';
        $hint = str_repeat('x', 999 - strlen($url)).' '.$url;
        $data = [
            'code' => 'HINT-TEST', 'name' => 'Helper text test', 'category' => 'visitor',
            'consultation_price_nzd' => 250, 'consultation_duration_minutes' => 30,
            'estimated_minutes' => 15, 'icon' => 'Globe', 'active' => true,
            'checklist_items' => [['key' => 'passport', 'label' => 'Passport', 'hint' => $hint]],
        ];
        $this->actingAs($this->immigrationUser());
        $url = '/portal/immigration/visa-types';
        $this->post($url, $data)->assertRedirect()->assertSessionHasNoErrors();
        $visa = VisaType::where('code', 'HINT-TEST')->sole();
        $this->assertSame($hint, $visa->checklist_items[0]['hint']);

        $data['checklist_items'][0]['hint'] = 'y'.substr($hint, 1);
        $this->post($url.'/'.$visa->id, $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($data['checklist_items'][0]['hint'], $visa->fresh()->checklist_items[0]['hint']);

        $data['checklist_items'][0]['hint'] .= 'z';
        $this->post($url.'/'.$visa->id, $data)->assertSessionHasErrors('checklist_items.0.hint');
        $data['code'] = 'HINT-TOO-LONG';
        $data['name'] = 'Over limit helper text';
        $this->post($url, $data)->assertSessionHasErrors('checklist_items.0.hint');
    }
}
