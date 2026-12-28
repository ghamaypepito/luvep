<?php

namespace Tests\Feature;

use App\Mail\PortalCredentialsMessage;
use App\Models\{ActivityLog, Lead, MessageLog, MessageTemplate, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Hash, Mail};
use Tests\TestCase;

class PortalInvitationLoginDetailsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_view_authoritative_email_and_reset_the_passphrase_once(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'admin']);
        $delegate = User::factory()->create(['role' => 'sales', 'module_permissions' => ['portal_invitation']]);
        $lead = Lead::create([
            'first_name' => 'Portal', 'last_name' => 'Test', 'email' => 'contact@example.test',
            'portal_invitation_status' => 'accepted',
        ]);
        $oldPassword = 'Old-Passphrase-34';
        $account = User::factory()->create([
            'lead_id' => $lead->id, 'email' => 'login@example.test', 'role' => User::ROLE_LEAD,
            'password' => $oldPassword, 'is_active' => true,
        ]);
        $other = User::factory()->create(['role' => User::ROLE_LEAD, 'password' => 'Unrelated-Password-47']);
        $path = "/admin/leads/{$lead->id}/portal-invitation";

        $this->actingAs($delegate)->getJson($path.'/login-details')->assertForbidden();
        $this->postJson($path.'/reset-password', ['confirm_reset' => true])->assertForbidden();
        $this->actingAs($admin)->getJson($path.'/login-details')->assertOk()
            ->assertJsonPath('email', $account->email)
            ->assertJsonPath('login_url', route('login'))
            ->assertJsonMissingPath('password');
        $this->assertTrue(Hash::check($oldPassword, $account->fresh()->password));
        $this->postJson($path.'/reset-password')->assertUnprocessable();
        $this->assertTrue(Hash::check($oldPassword, $account->fresh()->password));

        $reset = $this->postJson($path.'/reset-password', ['confirm_reset' => true])
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('credentials.email', $account->email);
        $password = $reset->json('credentials.password');
        $this->assertMatchesRegularExpression('/\A[A-Z][A-Za-z]{9}[0-9]{2}\z/', $password);
        $this->assertTrue(Hash::check($password, $account->fresh()->password));
        $this->assertFalse(Hash::check($oldPassword, $account->fresh()->password));
        $this->assertTrue(Hash::check('Unrelated-Password-47', $other->fresh()->password));
        $this->assertNull(session('generated_credentials'));
        $this->getJson($path.'/login-details')->assertJsonMissingPath('password')->assertDontSee($password);
        $audit = ActivityLog::where('action', 'lead.portal_credentials.reset')->sole();
        $this->assertSame($admin->id, $audit->user_id);
        $this->assertSame($account->id, $audit->properties['account_id']);
        $this->assertStringNotContainsString($password, json_encode($audit, JSON_THROW_ON_ERROR));

        $this->post('/logout');
        $this->post('/login', ['email' => $account->email, 'password' => $oldPassword])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post('/login', ['email' => $account->email, 'password' => $password])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($account->fresh());

        $this->post('/logout');
        $this->post('/login', ['email' => $account->email, 'password' => $password])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($account->fresh());
    }

    public function test_generated_passphrase_is_delivered_without_exposing_it_in_message_history(): void
    {
        Mail::fake();
        MessageTemplate::create([
            'key' => 'send_portal_credentials', 'name' => 'Test portal credentials', 'department' => 'immigration',
            'channels' => ['email'], 'email_subject' => 'Access to the portal',
            'email_body' => 'Sign in using {{portal_username}} and {{password}}.', 'is_active' => true,
        ]);
        $staff = User::factory()->create(['role' => 'admin']);
        $lead = Lead::create([
            'first_name' => 'Test', 'last_name' => 'Invitee', 'email' => 'invitee@example.test',
            'portal_invitation_status' => 'pending',
        ]);
        $response = $this->actingAs($staff)->postJson("/admin/leads/{$lead->id}/portal-invitation/generate-credentials")
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $password = $response->json('credentials.password');
        $this->assertMatchesRegularExpression('/\A[A-Z][A-Za-z]{9}[0-9]{2}\z/', $password);
        $this->assertTrue(Hash::check($password, $lead->portalUser()->sole()->password));
        Mail::assertQueued(PortalCredentialsMessage::class, fn ($mail) => $mail->hasTo($lead->email)
            && str_contains($mail->markdownBody, $password));
        $log = MessageLog::where('template_key', 'send_portal_credentials')->sole();
        $this->assertStringNotContainsString($password, json_encode($log, JSON_THROW_ON_ERROR));
        $this->assertNull(session('generated_credentials'));
    }
}
