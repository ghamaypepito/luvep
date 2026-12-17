<?php

namespace Tests\Feature\Immigration;

use App\Models\{Lead, LeadDocument, User, VisaType};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Mail, Notification, Storage};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FamilyVifAccessTest extends TestCase
{
    use RefreshDatabase;

    public static function familySizes(): array
    {
        return [[2], [3]];
    }

    #[DataProvider('familySizes')]
    public function test_shared_login_preserves_each_case_assessment_and_document(int $size): void
    {
        $this->withoutVite();
        Mail::fake();
        Notification::fake();
        Storage::fake('local');
        $visa = VisaType::create(['code' => 'TEST-VISITOR', 'name' => 'Test Family Visitor Visa', 'category' => 'Visitor']);
        $staff = User::factory()->create(['role' => 'admin']);
        $family = collect(['Aster', 'Birch', 'Cedar'])->take($size)->map(fn ($name) => $this->makeCase($name, $visa));
        $primary = $family->first();
        $extra = $this->makeCase('Unapproved', $visa);
        $wrongEmail = $this->makeCase('Different email', $visa, 'other@example.test');
        $grant = "/admin/leads/{$primary->id}/portal-invitation";
        $ids = $family->skip(1)->pluck('id')->all();

        if ($size === 2) {
            $this->actingAs($staff)->post($grant.'/generate-credentials', ['family_case_ids' => $ids])
                ->assertRedirect()->assertSessionHasNoErrors();
            $client = $primary->portalUser()->sole();
        } else {
            $primary->update(['portal_invitation_status' => 'accepted']);
            $client = User::factory()->create(['role' => 'lead', 'lead_id' => $primary->id, 'email' => $primary->email]);
            $this->actingAs($client)->get('/portal/lead/forms')->assertInertia(fn ($page) => $page->has('cards', 3));
        }

        $this->actingAs($staff)->post($grant.'/family-cases', ['family_case_ids' => [$wrongEmail->id]])
            ->assertRedirect()->assertSessionHasErrors('error');
        foreach ([1, 2] as $attempt) {
            $this->post($grant.'/family-cases', ['family_case_ids' => $ids])->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->actingAs($client)->get('/portal/lead/forms')->assertInertia(fn ($page) => $page
            ->has('cards', $size + 2)->where('cards.0.title', 'Visa Assessment — Test Family Visitor Visa (Aster Example)'));

        $this->get("/portal/lead/visa-assessment?case={$extra->id}")->assertNotFound();
        $this->post("/portal/lead/visa-assessment/family-start?case={$extra->id}")->assertNotFound();
        $this->post("/portal/lead/vif?case={$extra->id}")->assertNotFound();
        $this->get("/portal/lead/vif?case={$extra->id}")->assertNotFound();
        $this->post("/portal/lead/visa-assessment?case={$extra->id}", ['field_values' => []])->assertNotFound();
        $this->assertNull($extra->fresh()->assessment_id);

        foreach ($family as $index => $case) {
            $url = "/portal/lead/visa-assessment?case={$case->id}";
            $start = "/portal/lead/visa-assessment/family-start?case={$case->id}";
            $this->post($start)->assertRedirect($url);
            $this->post($start)->assertRedirect($url);
            $this->get($url)->assertInertia(fn ($page) => $page
                ->where('assessment_applicant', $case->first_name.' Example')
                ->where('assessment.save_url', $url)
                ->where('assessment.type', 'visitor'));
            $this->assertSame($case->first_name, $case->fresh()->assessment->intakeable->first_name);

            $this->post($url, ['field_values' => ['current_country' => 'Country '.$index, 'first_name' => 'Other applicant']])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertDatabaseMissing('lead_documents', ['lead_id' => $case->id, 'source_variant' => 'vif']);

            $this->post($url, ['field_values' => [], 'submit_assessment' => true])->assertRedirect()->assertSessionHasNoErrors();
            $document = LeadDocument::where('lead_id', $case->id)->where('source_variant', 'vif')->sole();
            Storage::disk('local')->assertExists($document->file_path);
            $this->assertSame($case->first_name.' Example VIF.pdf', $document->original_name);
            $this->assertSame('Country '.$index, $case->fresh()->assessment->intakeable->current_country);
            $this->get("/portal/lead/vif?case={$case->id}")->assertForbidden();
        }
        $this->assertCount($size, $family->map(fn ($case) => $case->fresh()->assessment_id)->unique());
        $this->actingAs($staff);
        foreach ($family as $index => $case) {
            $vif = $this->get("/portal/immigration/cases/{$case->id}/profile?tab=documents")->assertOk()->inertiaProps()['vif'];
            $this->assertSame($case->fresh()->assessment->intakeable_id, $vif['id']);
            $this->get($vif['preview_url'])->assertOk()->assertSee('Country '.$index);
        }
        $child = $family->last();
        $this->post("/admin/leads/{$child->id}/portal-invitation/revoke")->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($client)->get("/portal/lead/visa-assessment?case={$child->id}")->assertNotFound();
        $this->assertDatabaseHas('lead_documents', ['lead_id' => $child->id, 'source_variant' => 'vif']);
    }

    private function makeCase(string $name, VisaType $visa, string $email = 'family@example.test'): Lead
    {
        return Lead::create([
            'first_name' => $name, 'last_name' => 'Example', 'email' => $email,
            'is_immigration_case' => true, 'inz_visa_type' => $visa->name,
            'portal_invitation_status' => 'pending',
        ]);
    }
}
