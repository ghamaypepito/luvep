<?php

namespace Tests\Feature\Affiliates;

use App\Mail\AffiliatePortalCredentials;
use App\Models\AffiliateApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class AffiliateInvitationCredentialsTest extends TestCase
{
    use RefreshDatabase;

    public function test_generated_passwords_are_independent_and_work_without_expiry(): void
    {
        Mail::fake();
        $admin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $company = User::factory()->create(['role' => User::ROLE_AGENT, 'is_active' => true]);
        $application = $this->application([
            'email' => $company->email, 'user_id' => $company->id, 'decision' => 'approved',
            'applicant_type' => 'company', 'verified_at' => now(), 'activated_at' => now(),
            'portal_access_requested_at' => now(), 'portal_access_approved_by' => $admin->id,
        ]);
        $one = User::factory()->unverified()->create(['role' => User::ROLE_SUB_AGENT, 'parent_agent_id' => $company->id, 'is_active' => false]);
        $two = User::factory()->unverified()->create(['role' => User::ROLE_SUB_AGENT, 'parent_agent_id' => $company->id, 'is_active' => false]);
        foreach ([$one, $two] as $representative) {
            $representative->forceFill(['affiliate_company_representative' => true])->saveQuietly();
        }
        $base = "/admin/portal-invitations/affiliates/{$company->id}/credentials";
        $this->actingAs($admin)->get('/admin/portal-invitations/affiliates')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('invitations.data.0.credential_recipients', 3));
        $passwords = [];
        foreach ([$company, $one, $two] as $recipient) {
            $url = $recipient->is($company) ? $base : $base.'/'.$recipient->id;
            $response = $this->postJson($url)->assertOk()->assertJsonPath('mail_sent', true);
            $instructions = $response->json('instructions');
            Mail::assertSent(AffiliatePortalCredentials::class, fn ($mail) => $mail->hasTo($recipient->email)
                && $mail->hasCc('eireen@dimmigration.co') && $mail->instructions === $instructions);
            preg_match('/^Password: (.+)$/m', $instructions, $match);
            $passwords[$recipient->id] = $match[1];
            $this->assertTrue(Hash::check($match[1], $recipient->fresh()->password));
        }
        $this->assertCount(3, array_unique($passwords));
        $this->postJson($base.'/'.$one->id)->assertUnprocessable()->assertJsonValidationErrors('confirm_reset');
        $this->postJson($base.'/'.$one->id, ['confirm_reset' => true])->assertOk();
        $this->assertFalse(Hash::check($passwords[$one->id], $one->fresh()->password));
        $this->assertNull($two->fresh()->email_verified_at);
        $this->travel(3)->days();
        auth()->logout();
        $this->post('/login', ['email' => $two->email, 'password' => $passwords[$two->id]])
            ->assertRedirect('/portal/sub-agent/dashboard');
        $this->assertAuthenticatedAs($two);
        $this->assertTrue($two->fresh()->companyRepresentativePortalAvailable());
        $this->postJson($base)->assertForbidden();
        $this->actingAs($admin)->postJson($base.'/'.($two->id + 1000))->assertNotFound();
        $application->update(['portal_access_approved_by' => null]);
        $this->postJson($base)->assertUnprocessable();
    }

    public function test_only_unlinked_applications_can_be_deleted(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $partner = User::factory()->create(['role' => User::ROLE_AGENT, 'is_active' => true]);
        $linked = $this->application(['user_id' => $partner->id, 'email' => $partner->email]);
        $unlinked = $this->application([]);
        $root = '/admin/agents/applications/';

        $this->actingAs($partner)->delete($root.$unlinked->id)->assertForbidden();
        $this->actingAs($admin)->deleteJson($root.$linked->id)
            ->assertUnprocessable()->assertJsonValidationErrors('application');
        $this->delete($root.$unlinked->id)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('affiliate_applications', ['id' => $unlinked->id]);
        $this->assertDatabaseHas('affiliate_applications', ['id' => $linked->id]);
    }

    private function application(array $attributes): AffiliateApplication
    {
        return AffiliateApplication::create($attributes + [
            'uuid' => (string) Str::uuid(), 'name' => 'Affiliate QA', 'email' => 'unlinked@example.test',
            'phone' => '0210000000', 'location' => 'Auckland', 'submitted_at' => now(),
        ]);
    }
}
