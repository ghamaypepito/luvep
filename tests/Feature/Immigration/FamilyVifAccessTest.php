<?php

namespace Tests\Feature\Immigration;

use App\Models\{Lead, LeadDocument, User, VisaType};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Hash, Mail, Notification, Password, Storage};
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
            $this->actingAs($staff)->postJson($grant.'/generate-credentials', ['family_case_ids' => $ids])
                ->assertOk()->assertJsonStructure(['credentials' => ['email', 'password']]);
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

    public function test_review_refreshes_case_email_and_requires_explicit_admin_selection(): void
    {
        $this->withoutVite();
        $visa = VisaType::create(['code' => 'FAMILY-REVIEW', 'name' => 'Family Review Visa', 'category' => 'Visitor']);
        $staff = User::factory()->create(['role' => 'admin']);
        $primary = $this->makeCase('Primary', $visa);
        $primary->update(['portal_invitation_status' => 'accepted']);
        $login = User::factory()->create(['role' => User::ROLE_LEAD, 'lead_id' => $primary->id, 'email' => $primary->email]);
        $member = $this->makeCase('Returning', $visa, 'previous@example.test');
        $member->update(['portal_invitation_status' => 'revoked']);
        $oldLogin = User::factory()->create(['role' => User::ROLE_REVOKED_LEAD, 'lead_id' => $member->id, 'email' => $member->email]);
        $unselected = $this->makeCase('Unselected', $visa, 'unrelated@example.test');
        $endpoint = "/admin/leads/{$primary->id}/portal-invitation";

        $this->actingAs($staff)->getJson($endpoint.'/family-review')->assertOk()
            ->assertJsonCount(0, 'candidates')->assertJsonCount(0, 'matching_cases');
        $member->update(['email' => ' FAMILY@example.test ']);
        $unselected->update(['email' => $primary->email, 'portal_invitation_status' => 'none']);
        $this->getJson($endpoint.'/family-review')->assertOk()->assertJsonPath('candidates.0.id', $member->id)
            ->assertJsonPath('candidates.1.id', $unselected->id);
        $this->assertNull($member->fresh()->family_assessment_user_id);

        $this->actingAs($login)->getJson($endpoint.'/family-review')->assertForbidden();
        $this->actingAs($staff)->post($endpoint.'/family-cases', [
            'reviewed_email' => 'previous@example.test', 'family_case_ids' => [$member->id],
        ])->assertSessionHasErrors('error');
        $this->post($endpoint.'/family-cases', [
            'reviewed_email' => $primary->email, 'family_case_ids' => [$member->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($login->id, $member->fresh()->family_assessment_user_id);
        $this->assertNull($unselected->fresh()->family_assessment_user_id);
        $this->getJson($endpoint.'/family-review')->assertOk()
            ->assertJsonCount(2, 'matching_cases')
            ->assertJsonPath('matching_cases.0.id', $member->id)
            ->assertJsonPath('matching_cases.0.approved', true)
            ->assertJsonPath('matching_cases.0.assessment_available', true)
            ->assertJsonPath('matching_cases.1.id', $unselected->id)
            ->assertJsonPath('matching_cases.1.approved', false)
            ->assertJsonPath('matching_cases.1.assessment_available', false)
            ->assertJsonCount(1, 'candidates')
            ->assertJsonPath('candidates.0.id', $unselected->id);
        $this->assertNull($unselected->fresh()->family_assessment_user_id);

        $unselected->update(['email' => 'unrelated@example.test']);
        $this->getJson($endpoint.'/family-review')->assertOk()
            ->assertJsonCount(1, 'matching_cases')
            ->assertJsonPath('matching_cases.0.approved', true)
            ->assertJsonCount(0, 'candidates');
        $this->assertSame(User::ROLE_REVOKED_LEAD, $oldLogin->fresh()->role);
        $this->assertDatabaseHas('activity_logs', ['action' => 'portal_invitation.family_assessment_approved', 'user_id' => $staff->id]);
        $this->post("/admin/leads/{$member->id}/portal-invitation/reset-password")->assertSessionHasErrors('error');

        $this->actingAs($login)->get('/portal/lead/forms')->assertInertia(fn ($page) => $page->has('cards', 4));
        $member->refresh()->update(['email' => 'new-address@example.test']);
        $this->assertNull($member->fresh()->family_assessment_user_id);
        $this->get('/portal/lead/forms')->assertInertia(fn ($page) => $page->has('cards', 3));
        $member->update(['email' => $primary->email]);
        $this->get('/portal/lead/forms')->assertInertia(fn ($page) => $page->has('cards', 3));

        // Reproduce an existing case whose email changed before this fix.
        Lead::whereKey($member->id)->update([
            'email' => 'new-address@example.test', 'family_assessment_user_id' => $login->id, 'portal_invitation_status' => 'accepted',
        ]);
        $member->refresh();
        $nextPrimary = $this->makeCase('Next Primary', $visa, $member->email);
        $nextPrimary->update(['portal_invitation_status' => 'accepted']);
        $nextLogin = User::factory()->create(['role' => User::ROLE_LEAD, 'lead_id' => $nextPrimary->id, 'email' => $member->email]);
        $nextEndpoint = "/admin/leads/{$nextPrimary->id}/portal-invitation";
        $this->actingAs($staff)->getJson($nextEndpoint.'/family-review')->assertJsonPath('candidates.0.id', $member->id);
        $this->assertSame($login->id, $member->fresh()->family_assessment_user_id);
        $this->post($nextEndpoint.'/family-cases', [
            'reviewed_email' => $member->email, 'family_case_ids' => [$member->id],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($nextLogin->id, $member->fresh()->family_assessment_user_id);
        $this->actingAs($nextLogin)->get('/portal/lead/forms')->assertInertia(fn ($page) => $page->has('cards', 4));
    }

    public function test_admin_can_release_a_revoked_email_after_the_former_case_moves_to_another_email(): void
    {
        $this->withoutVite();
        Mail::fake();
        config(['session.driver' => 'database']);
        $visa = VisaType::create(['code' => 'FAMILY-RECOVERY', 'name' => 'Family Recovery Visa', 'category' => 'Visitor']);
        $staff = User::factory()->create(['role' => 'admin']);
        $former = $this->makeCase('Former', $visa);
        $former->update(['portal_invitation_status' => 'accepted']);
        $old = User::factory()->create(['role' => User::ROLE_LEAD, 'lead_id' => $former->id, 'email' => $former->email]);
        $target = $this->makeCase('New Owner', $visa);
        $member = $this->makeCase('Approved Family', $visa);
        $endpoint = "/admin/leads/{$target->id}/portal-invitation";
        $data = ['reviewed_email' => $target->email, 'family_case_ids' => [$member->id], 'release_revoked_case_id' => $former->id];

        $this->actingAs($staff)->getJson($endpoint.'/family-review')->assertJsonPath('blocked', true);
        $this->post($endpoint.'/generate-credentials', $data)->assertSessionHasErrors('error');
        $this->post("/admin/leads/{$former->id}/portal-invitation/revoke")->assertSessionHasNoErrors();
        $this->getJson($endpoint.'/family-review')->assertJsonPath('blocked', true);
        $former->update(['email' => 'moved@example.test']);
        $this->getJson($endpoint.'/family-review')->assertJsonPath('recovery.case_id', $former->id)->assertJsonPath('blocked', false);
        $this->post($endpoint.'/generate-credentials', ['family_case_ids' => [$member->id]])->assertSessionHasErrors('error');
        $this->assertSame($target->email, $old->fresh()->email);
        $bad = $this->makeCase('Wrong Email', $visa, 'wrong@example.test');
        $this->post($endpoint.'/generate-credentials', array_replace($data, ['family_case_ids' => [$bad->id]]))->assertSessionHasErrors('error');
        $this->assertSame($target->email, $old->fresh()->email);

        Password::createToken($old);
        DB::table('sessions')->insert(['id' => 'old-family-session', 'user_id' => $old->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        $issued = $this->postJson($endpoint.'/generate-credentials', $data)->assertOk();
        $new = $target->portalUser()->sole();
        $this->assertSame($target->email, $new->email);
        $this->assertTrue(Hash::check($issued->json('credentials.password'), $new->password));
        $this->assertSame($new->id, $member->fresh()->family_assessment_user_id);
        $this->assertSame('revoked', $former->fresh()->portal_invitation_status);
        $this->assertSame($old->id, $former->portalUser()->sole()->id);
        $this->assertSame(User::ROLE_REVOKED_LEAD, $old->fresh()->role);
        $this->assertFalse($old->fresh()->is_active);
        $this->assertStringEndsWith('@portal.invalid', $old->fresh()->email);
        $this->assertDatabaseMissing('sessions', ['id' => 'old-family-session']);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $target->email]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'portal_invitation.revoked_email_released', 'user_id' => $staff->id]);
        $this->assertNull($former->fresh()->family_assessment_user_id);

        $this->actingAs($new)->get('/portal/lead/forms')->assertInertia(fn ($page) => $page->has('cards', 4));
        $this->get("/portal/lead/visa-assessment?case={$former->id}")->assertNotFound();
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
