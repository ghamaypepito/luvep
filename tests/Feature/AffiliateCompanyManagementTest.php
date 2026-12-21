<?php

namespace Tests\Feature;

use App\Mail\AffiliateApplicationMail;
use App\Mail\AffiliatePortalSetup;
use App\Models\AffiliateApplication;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class AffiliateCompanyManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_registration_can_send_now_or_defer_without_verifying_the_address(): void
    {
        Mail::fake();
        $admin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $this->actingAs($admin);

        foreach (['individual', 'company'] as $type) {
            foreach (['send', 'defer'] as $mode) {
                $email = "{$type}-{$mode}@example.test";
                $this->post('/admin/agents/applications/register', [
                    'applicant_type' => $type, 'name' => 'Test '.ucfirst($type),
                    'phone' => '0211234567', 'location' => 'Auckland', 'email' => $email, 'verification' => $mode,
                ])->assertRedirect()->assertSessionHasNoErrors();
                $application = AffiliateApplication::where('email', $email)->sole();
                $this->assertSame($type, $application->applicant_type);
                $this->assertNull($application->verified_at);
                $this->assertNull($application->consented_at);
                $approve = "/admin/agents/applications/{$application->id}/approve";
                if ($mode === 'send') {
                    Mail::assertQueued(AffiliateApplicationMail::class, fn ($mail) => $mail->hasTo($email));
                    $this->postJson($approve)->assertUnprocessable()->assertJsonValidationErrors('application');
                } else {
                    Mail::assertNotQueued(AffiliateApplicationMail::class, fn ($mail) => $mail->hasTo($email));
                    $this->post($approve)->assertRedirect()->assertSessionHasNoErrors();
                    $user = $application->fresh()->user;
                    $this->assertNotNull($user);
                    $this->assertFalse($user->is_active);
                    $this->assertNull($user->email_verified_at);
                    $this->post("/admin/agents/applications/{$application->id}/send-verification")->assertSessionHasNoErrors();
                    Mail::assertQueued(AffiliateApplicationMail::class, fn ($mail) => $mail->hasTo($email));
                    $this->post($application->signedUrl('verify'))->assertRedirect();
                    $this->assertNotNull($application->fresh()->verified_at);
                    $this->assertNotNull($user->fresh()->email_verified_at);
                    $this->assertFalse($user->fresh()->is_active);
                }
            }
        }
    }

    public function test_company_edits_and_representative_logins_are_independent_and_company_scoped(): void
    {
        Mail::fake();
        $admin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $company = $this->company('company@example.test');
        $another = $this->company('other-company@example.test');
        $ownLead = Lead::create(['first_name' => 'Company', 'last_name' => 'Referral', 'agent_id' => $company->user_id]);
        $otherLead = Lead::create(['first_name' => 'Other', 'last_name' => 'Referral', 'agent_id' => $another->user_id]);
        $base = "/admin/agents/applications/{$company->id}/company";
        $oldLink = $company->signedUrl('verify');
        $this->actingAs($admin)->patch($base, [
            'name' => 'Updated Company', 'email' => 'updated-company@example.test', 'phone' => '0219876555', 'location' => 'Wellington',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $company->refresh();
        $this->assertSame('Updated Company', $company->company);
        $this->assertSame('updated-company@example.test', $company->user->email);
        $this->assertNull($company->verified_at);
        $this->post($oldLink)->assertNotFound();

        foreach (['one', 'two'] as $name) {
            $this->actingAs($admin)->post($base.'/representatives', ['name' => 'Representative '.$name, 'email' => "{$name}@example.test"])->assertSessionHasNoErrors();
        }
        $one = User::where('email', 'one@example.test')->sole();
        $two = User::where('email', 'two@example.test')->sole();
        $this->assertFalse($one->is_active);
        $this->assertSame($company->user_id, $one->parent_agent_id);
        $this->patch("/admin/agents/applications/{$another->id}/company/representatives/{$one->id}", [
            'name' => 'Wrong company', 'email' => $one->email,
        ])->assertNotFound();
        $this->postJson($base.'/representatives', ['name' => 'Duplicate', 'email' => $company->email])
            ->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->patch($base."/representatives/{$one->id}", ['name' => 'Updated Representative', 'email' => 'new-one@example.test'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Updated Representative', $one->refresh()->name);
        foreach ([$one, $two] as $index => $representative) {
            $this->actingAs($admin)->post($base."/representatives/{$representative->id}/invite")->assertSessionHasNoErrors();
            $this->assertNull($representative->fresh()->email_verified_at);
            $mail = Mail::sent(AffiliatePortalSetup::class, fn ($item) => $item->hasTo($representative->email))->sole();
            $token = basename(parse_url($mail->setupUrl, PHP_URL_PATH));
            $password = 'RepresentativePassword'.($index + 10);
            auth()->logout();
            $this->post('/reset-password', [
                'email' => $representative->email, 'token' => $token,
                'password' => $password, 'password_confirmation' => $password,
            ])->assertRedirect('/login');
            $this->post('/login', ['email' => $representative->email, 'password' => $password])
                ->assertRedirect('/portal/sub-agent/dashboard');
            $this->assertAuthenticatedAs($representative);
            $this->get("/portal/sub-agent/leads/{$ownLead->id}")->assertOk();
            $this->get("/portal/sub-agent/leads/{$otherLead->id}")->assertNotFound();
            $this->get('/portal/agent/dashboard')->assertForbidden();
        }
        $this->actingAs($admin)->delete($base."/representatives/{$one->id}")->assertSessionHasNoErrors();
        $this->assertSoftDeleted('users', ['id' => $one->id]);
        $this->assertTrue($two->fresh()->companyRepresentativePortalAvailable());
        $company->user->update(['is_active' => false]);
        $this->actingAs($two->fresh())->get('/portal/sub-agent/dashboard')->assertForbidden();
    }

    private function company(string $email): AffiliateApplication
    {
        $user = User::factory()->create(['email' => $email, 'role' => 'agent', 'is_active' => true]);

        return AffiliateApplication::create([
            'uuid' => (string) Str::uuid(), 'name' => 'Registered Company', 'email' => $email,
            'phone' => '0211234567', 'location' => 'Auckland', 'applicant_type' => 'company',
            'decision' => 'approved', 'verified_at' => now(), 'submitted_at' => now(), 'activated_at' => now(),
            'consented_at' => now(), 'user_id' => $user->id,
        ]);
    }
}
