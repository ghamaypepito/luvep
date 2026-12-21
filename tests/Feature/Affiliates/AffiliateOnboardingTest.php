<?php

namespace Tests\Feature\Affiliates;

use App\Mail\AffiliateAgreementInvitation;
use App\Mail\AffiliateApplicationMail;
use App\Mail\AffiliatePortalSetup;
use App\Models\ActivityLog;
use App\Models\AffiliateApplication;
use App\Models\AgentAgreement;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AffiliateOnboardingTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAC0lEQVQImWNgQAYAAA4AAbGa6gYAAAAASUVORK5CYII=';

    public function test_company_type_and_name_survive_draft_resume_and_approval(): void
    {
        Mail::fake();
        $input = ['applicant_type' => 'company', 'email' => 'company@example.test', 'consent' => 1, 'intent' => 'save'];
        $this->post('/affiliate/apply', $input + ['name' => ''])->assertSessionHasErrors('name');
        $this->post('/affiliate/apply', $input + ['name' => 'Harbour Education'])->assertRedirect()->assertSessionHasNoErrors();
        $draft = AffiliateApplication::sole();
        $this->assertSame('company', $draft->applicant_type);
        $this->assertSame('Harbour Education', $draft->company);
        $this->post($this->signed($draft, 'verify'))->assertRedirect();
        $this->get($this->signed($draft, 'status'))->assertInertia(fn ($page) => $page
            ->where('draft.name', 'Harbour Education')->where('draft.applicant_type', 'company'));
        $this->post($this->signed($draft, 'save'), [
            'intent' => 'submit', 'draft_version' => 0, 'name' => 'Harbour Education Ltd',
            'phone' => '0210000000', 'location' => 'Auckland',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Harbour Education Ltd', $draft->fresh()->company);
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post("/admin/agents/applications/{$draft->id}/approve")->assertRedirect()->assertSessionHasNoErrors();
        $partner = $draft->fresh()->user;
        $this->assertSame('Harbour Education Ltd', $partner->name);
        $this->assertFalse($partner->is_active);
        $this->get("/admin/agents/{$partner->id}")->assertInertia(fn ($page) => $page
            ->where('agent.name', 'Harbour Education Ltd')->where('agent.applicant_type', 'company'));
    }

    public function test_application_list_reuses_partner_lifecycle_and_keeps_archived_records_viewable(): void
    {
        Mail::fake();
        $admin = User::factory()->create(['role' => 'admin']);
        $application = $this->application();
        $partner = $this->approve($application, $admin);
        $partner->update(['is_active' => true]);
        $application->update(['activated_at' => now()]);
        $lead = Lead::create(['first_name' => 'Existing', 'last_name' => 'Referral', 'email' => 'referral@example.test', 'agent_id' => $partner->id]);
        $list = '/admin/agents/applications';
        $lifecycle = "/admin/agents/{$partner->id}/lifecycle";

        $this->get($list)->assertInertia(fn ($page) => $page
            ->where('applications.data.0.applicant_type', 'individual')
            ->where('applications.data.0.account_actions.0', 'disable')
            ->where('applications.data.0.account_actions.1', 'archive')
            ->where('applications.data.0.archive_url', null));
        $this->post("{$list}/{$application->id}/archive")->assertSessionHasErrors('application');
        $this->from($list)->post($lifecycle, ['action' => 'disable', 'expected' => 'active'])->assertRedirect($list)->assertSessionHasNoErrors();
        $this->get($list)->assertInertia(fn ($page) => $page->where('applications.data.0.status', 'Disabled'));
        $this->from($list)->post($lifecycle, ['action' => 'archive', 'expected' => 'disabled'])->assertRedirect($list)->assertSessionHasNoErrors();
        $this->get($list)->assertInertia(fn ($page) => $page->has('applications.data', 0));
        $this->get($list.'?archived=1')->assertInertia(fn ($page) => $page->where('applications.data.0.status', 'Archived'));
        $this->assertSame($partner->id, $lead->fresh()->agent_id);
        $this->get("{$list}/{$application->id}")->assertOk();

        $this->post('/affiliate/apply', [
            'name' => 'Unlinked applicant', 'email' => 'unlinked@example.test', 'intent' => 'save', 'consent' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $draft = AffiliateApplication::where('email', 'unlinked@example.test')->sole();
        $this->post($this->signed($draft, 'verify'))->assertRedirect();
        $archiveDraft = "{$list}/{$draft->id}/archive";
        $this->actingAs(User::factory()->create(['role' => 'education']))->post($archiveDraft)->assertForbidden();
        $this->actingAs($admin)->from($list)->post($archiveDraft)->assertRedirect($list)->assertSessionHasNoErrors();
        $this->assertNotNull($draft->fresh()->archived_at);
        $this->get("{$list}/{$draft->id}")->assertInertia(fn ($page) => $page
            ->where('application.status', 'Archived')->where('application.approve_url', null));
        $this->get($this->signed($draft, 'status'))->assertInertia(fn ($page) => $page
            ->where('application.status', 'Archived')->where('draft', null)->where('verifyUrl', null));
        $this->post($this->signed($draft, 'save'), ['intent' => 'save', 'draft_version' => 0, 'name' => 'Changed'])->assertSessionHasErrors('application');
    }

    public function test_draft_can_be_saved_resumed_and_submitted_only_by_its_verified_owner(): void
    {
        Mail::fake();
        $input = ['name' => 'Draft Partner', 'email' => 'draft@example.test', 'consent' => 1, 'intent' => 'save'];
        $this->post('/affiliate/apply', $input)->assertRedirect('/affiliate/apply')->assertSessionHasNoErrors();
        $draft = AffiliateApplication::sole();
        $this->assertNull($draft->submitted_at);
        $this->assertDatabaseMissing('users', ['email' => $draft->email]);
        $link = Mail::queued(AffiliateApplicationMail::class)->first()->link;
        $page = $this->get($link)->assertOk()->viewData('page')['props'];
        $this->assertNull($page['draft']);
        $save = $this->signed($draft, 'save');
        $this->post($save, ['intent' => 'save', 'draft_version' => 0, 'name' => 'Changed'])->assertForbidden();
        $this->post($page['verifyUrl'])->assertRedirect();
        $this->assertSame('Draft', $draft->fresh()->status());
        $page = $this->get($link)->viewData('page')['props'];
        $this->assertSame($draft->email, $page['draft']['email']);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post("/admin/agents/applications/{$draft->id}/approve")->assertSessionHasErrors('application');
        $this->get("/admin/agents/applications/{$draft->id}")->assertInertia(fn ($p) => $p->where('application.approve_url', null));
        Auth::logout();
        $this->post('/affiliate/apply', $input + ['phone' => 'attacker'])->assertRedirect();
        $this->assertSame('', $draft->fresh()->phone);
        $this->post($save, ['intent' => 'save', 'draft_version' => 0, 'name' => 'Updated Draft', 'email' => 'other@example.test'])->assertRedirect();
        $this->assertSame('draft@example.test', $draft->fresh()->email);
        $this->post($save, ['intent' => 'save', 'draft_version' => 0, 'name' => 'Stale'])->assertSessionHasErrors('draft_version');
        $this->assertSame('Updated Draft', $draft->fresh()->name);
        $this->post($save, ['intent' => 'submit', 'draft_version' => 1, 'name' => 'Updated Draft'])->assertSessionHasErrors(['phone', 'location']);
        $this->post($save, ['intent' => 'submit', 'draft_version' => 1, 'name' => 'Updated Draft', 'phone' => '123', 'location' => 'Canada'])->assertRedirect();
        $this->assertNotNull($draft->fresh()->submitted_at);
        $this->post($save, ['intent' => 'save', 'draft_version' => 2, 'name' => 'Too Late'])->assertSessionHasErrors('application');
        $this->assertSame('Awaiting review', $draft->fresh()->status());
        $this->actingAs($admin)->post("/admin/agents/applications/{$draft->id}/approve")->assertRedirect();
        $this->assertFalse($draft->fresh()->user->is_active);
        $this->get('/admin/agents/applications?search=draft%40example.test')->assertInertia(fn ($page) => $page
            ->where('applications.data.0.email', 'draft@example.test')
            ->where('applications.data.0.status', 'Awaiting signatures'));
        $this->get('/admin/agents?account_state=awaiting_signatures')->assertInertia(fn ($page) => $page
            ->where('agents.0.email', 'draft@example.test')->where('agents.0.account_state', 'awaiting_signatures'));
        $this->assertDatabaseCount('leads', 0);
    }

    public function test_admin_can_grant_early_access_without_an_agreement_and_later_collect_signatures(): void
    {
        Mail::fake();
        Storage::fake('local');
        $application = $this->application();
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Approving Admin']);
        $partner = $this->approve($application, $admin);
        $staff = User::factory()->create(['role' => 'education', 'portal_access' => ['admin'], 'module_permissions' => ['portal_invitation']]);
        $list = '/admin/portal-invitations/affiliates';
        $endpoint = "{$list}/{$partner->id}/grant-early-access";
        $reason = 'Partner onboarding is time-sensitive.';

        $this->post($endpoint, ['reason' => $reason])->assertSessionHasErrors('error');
        $this->actingAs($staff)->post("/affiliate-partners/{$partner->id}/portal-invitation")->assertRedirect()->assertSessionHasNoErrors();
        $this->post($endpoint, ['reason' => $reason])->assertForbidden();
        $this->get($list)->assertForbidden();
        $this->actingAs($admin)->post($endpoint, ['reason' => '   '])->assertSessionHasErrors('reason');
        $this->post("{$list}/{$partner->id}/approve")->assertSessionHasErrors('error');
        $this->get($list)->assertInertia(fn ($page) => $page
            ->where('invitations.data.0.status', 'Awaiting signatures')
            ->where('invitations.data.0.approve_url', null)
            ->where('invitations.data.0.early_access_url', route('admin.portal-invitations.affiliates.grant-early-access', $partner)));
        Mail::assertNotSent(AffiliatePortalSetup::class);

        $this->post($endpoint, ['reason' => $reason])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($endpoint, ['reason' => 'Do not overwrite.'])->assertSessionHasErrors('error');
        Mail::assertSent(AffiliatePortalSetup::class, 1);
        Mail::assertSent(AffiliatePortalSetup::class, fn ($mail) => $mail->hasTo($application->email));
        $this->assertTrue($partner->fresh()->is_active);
        $this->assertNotNull($application->fresh()->activated_at);
        $this->assertNull($application->fresh()->agreement_id);
        $this->assertNull($application->fresh()->agreement_signed_at);
        $this->assertSame('Early access granted', $application->fresh()->status());
        $log = ActivityLog::where('action', 'affiliate.portal_access.early_granted')->sole();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertEquals($application->id, $log->entity_id);
        $this->assertSame($reason, $log->properties['reason']);
        $this->assertNotNull($log->created_at);
        $this->get($list)->assertInertia(fn ($page) => $page
            ->where('invitations.data.0.approved_by', $admin->name)
            ->where('invitations.data.0.approved_at', $application->fresh()->activated_at->toIso8601String())
            ->where('invitations.data.0.early_access_reason', $reason)
            ->where('invitations.data.0.agreement_pending', true)
            ->where('invitations.data.0.early_access_url', null));

        $this->post("/admin/agents/{$partner->id}/agreement/generate")->assertRedirect()->assertSessionHasNoErrors();
        $agreement = AgentAgreement::sole();
        $this->assertEquals($agreement->id, $application->fresh()->agreement_id);
        $this->post("/admin/agents/{$partner->id}/agreement/send?agreement={$agreement->id}")->assertRedirect()->assertSessionHasNoErrors();
        $this->post("/admin/agents/{$partner->id}/agreement/sign?agreement={$agreement->id}", [
            'signer_name' => 'EP', 'signature_data' => self::PNG,
        ])->assertRedirect()->assertSessionHasNoErrors();
        Auth::logout();
        $page = $this->get($this->signed($application, 'status', $agreement))->assertOk()->viewData('page')['props'];
        $this->assertNotEmpty($page['agreement']['sign_url']);
        $this->assertArrayNotHasKey('early_access_reason', $page['application']);
        $this->post($page['agreement']['sign_url'], [
            'signer_name' => 'Applicant', 'signature_data' => self::PNG,
            'agreement_id' => $agreement->id, 'terms_accepted' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull($application->fresh()->agreement_signed_at);
        $this->assertSame('Activated', $application->fresh()->status());
        $this->assertSame($reason, $application->fresh()->portal_access_early_reason);
        Mail::assertSent(AffiliatePortalSetup::class, 1);
    }

    public function test_private_agreement_review_is_inline_and_selected_version_only(): void
    {
        $this->freezeTime();
        $app = $this->application();
        $admin = User::factory()->create(['role' => 'admin']);
        $partner = $this->approve($app, $admin);
        $this->post("/admin/agents/{$partner->id}/agreement/generate")->assertRedirect();
        $agreement = AgentAgreement::sole();
        Auth::logout();
        $page = $this->get($this->signed($app, 'status', $agreement))->viewData('page')['props'];
        $this->assertNotEmpty($page['agreement']['review_url']);
        $this->get($page['agreement']['review_url'])->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertSee('Synthetic Applicant');
        $this->get($page['agreement']['review_url'].'&unexpected=1')->assertForbidden();
        $this->get($this->signed($app, 'review', $agreement, now()->subMinute()))->assertForbidden();
        $this->assertFalse($partner->fresh()->is_active);
        $this->assertNull($agreement->fresh()->agent_signed_at);
        $this->actingAs($admin)->post("/admin/agents/{$partner->id}/agreement/send?agreement={$agreement->id}")->assertRedirect();
        Auth::logout();
        $this->get($this->signed($app, 'status'))->assertRedirect($this->signed($app, 'status', $agreement));
        $this->actingAs($admin)->post("/admin/agents/{$partner->id}/agreement/generate")->assertRedirect();
        Auth::logout();
        $this->get($page['agreement']['review_url'])->assertNotFound();
    }

    private function application(): AffiliateApplication
    {
        Mail::fake();
        Storage::fake('local');
        $this->post('/affiliate/apply', [
            'name' => 'Synthetic Applicant', 'email' => 'Applicant@Example.test', 'phone' => '12345', 'location' => 'Toronto', 'company' => 'Example Co', 'consent' => 1,
        ])->assertRedirect('/affiliate/apply');
        $app = AffiliateApplication::sole();
        $this->assertSame('applicant@example.test', $app->email);
        Mail::assertQueued(AffiliateApplicationMail::class, fn ($mail) => $mail->hasTo($app->email));
        $this->assertDatabaseMissing('users', ['email' => $app->email]);
        $this->assertDatabaseCount('leads', 0);
        $this->assertNotNull($app->consented_at);

        return $app;
    }

    private function signed(AffiliateApplication $app, string $action, ?AgentAgreement $agreement = null, $expiry = null): string
    {
        return $app->signedUrl($action, $agreement?->id, $expiry ?? now()->addHour());
    }

    private function approve(AffiliateApplication $app, User $admin): User
    {
        $link = Mail::queued(AffiliateApplicationMail::class)->first()->link;
        $page = $this->get($link)->assertOk()->viewData('page')['props'];
        $this->assertNull($page['agreement']);
        $this->post($page['verifyUrl'])->assertRedirect();
        $this->assertDatabaseMissing('users', ['email' => $app->email]);
        $this->actingAs($admin)->post("/admin/agents/applications/{$app->id}/approve")->assertRedirect();
        $user = $app->refresh()->user;
        $this->assertFalse($user->is_active);
        $this->assertNull($user->ensureReferralCode());

        return $user;
    }

    public static function orders(): array
    {
        return [['agent'], ['company']];
    }

    #[DataProvider('orders')]
    public function test_activation_requires_approval_and_both_signatures_once(string $first): void
    {
        $app = $this->application();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post("/admin/agents/applications/{$app->id}/approve")->assertSessionHasErrors('application');
        $user = $this->approve($app, $admin);
        $user->update(['password' => 'SyntheticPassword8']);
        Auth::logout();
        $this->post('/login', ['email' => $user->email, 'password' => 'SyntheticPassword8'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->actingAs($admin)->post("/admin/users/{$user->id}/toggle-active", ['action' => 'activate', 'expected' => 'awaiting_signatures'])->assertSessionHasErrors('user');
        $this->post("/admin/agents/{$user->id}/lifecycle", ['action' => 'disable', 'expected' => 'awaiting_signatures'])->assertSessionHasErrors('user');
        $this->post("/admin/agents/{$user->id}/agreement/generate")->assertRedirect();
        $agreement = AgentAgreement::sole();
        $this->assertEquals($agreement->id, $app->refresh()->agreement_id);
        $this->post("/admin/agents/{$user->id}/agreement/send?agreement={$agreement->id}")->assertRedirect();
        Mail::assertSent(AffiliateAgreementInvitation::class, fn ($mail) => $mail->hasTo($app->email) && str_contains($mail->render(), 'signature='));
        $sign = $this->signed($app, 'sign', $agreement);
        $payload = ['signer_name' => 'Applicant', 'signature_data' => self::PNG, 'agreement_id' => $agreement->id, 'terms_accepted' => 1];
        $doSign = function (string $side) use ($admin, $user, $agreement, $payload, $sign) {
            if ($side === 'company') {
                return $this->actingAs($admin)->post("/admin/agents/{$user->id}/agreement/sign?agreement={$agreement->id}", $payload);
            }
            Auth::logout();

            return $this->post($sign, $payload);
        };
        $this->get($this->signed($app, 'status', $agreement))->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('Cache-Control', 'no-store, private');
        $this->post($sign, ['terms_accepted' => 0] + $payload)->assertSessionHasErrors('terms_accepted');
        $this->post($sign, ['agreement_id' => $agreement->id + 1] + $payload)->assertUnprocessable();
        $doSign($first)->assertRedirect();
        $this->assertFalse($user->fresh()->is_active);
        $this->assertNull($app->fresh()->activated_at);
        $staff = User::factory()->create(['role' => 'education']);
        $request = "/affiliate-partners/{$user->id}/portal-invitation";
        $invitation = "/admin/portal-invitations/affiliates/{$user->id}";
        $this->actingAs($staff)->post($request)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($request)->assertRedirect();
        $this->assertSame(1, ActivityLog::where('action', 'affiliate.portal_access.requested')->count());
        $this->post($invitation.'/approve')->assertForbidden();
        $this->actingAs($admin)->post($invitation.'/approve')->assertSessionHasErrors('error');
        $doSign($first === 'agent' ? 'company' : 'agent')->assertRedirect();
        $this->assertFalse($user->fresh()->is_active);
        $this->assertSame('Awaiting portal approval', $app->fresh()->status());
        Mail::assertNotSent(AffiliatePortalSetup::class);
        $this->actingAs($admin)->get('/admin/portal-invitations/affiliates')->assertInertia(fn ($page) => $page
            ->where('invitations.data.0.status', 'Pending approval')
            ->where('invitations.data.0.sign_in_url', null));
        $this->post($invitation.'/approve')->assertRedirect()->assertSessionHasNoErrors();
        $this->post($invitation.'/approve')->assertSessionHasErrors('error');
        Mail::assertSent(AffiliatePortalSetup::class, 1);
        $this->travel(61)->minutes();
        $this->post($invitation.'/resend')->assertRedirect()->assertSessionHasNoErrors();
        Mail::assertSent(AffiliatePortalSetup::class, 2);
        $setup = Mail::sent(AffiliatePortalSetup::class)->last();
        $this->assertTrue($setup->hasTo($app->email));
        parse_str(parse_url($setup->setupUrl, PHP_URL_QUERY), $setupQuery);
        $this->assertSame($app->email, $setupQuery['email']);
        Auth::logout();
        $reset = [
            'email' => $app->email,
            'token' => basename(parse_url($setup->setupUrl, PHP_URL_PATH)),
            'password' => 'NewSyntheticPassword34!',
            'password_confirmation' => 'NewSyntheticPassword34!',
        ];
        $this->post('/reset-password', $reset)->assertRedirect('/login');
        $this->post('/reset-password', $reset)->assertSessionHasErrors('email');
        $this->post('/login', ['email' => $app->email, 'password' => $reset['password']])->assertRedirect('/portal/agent/dashboard');
        $this->get('/portal/agent/leads')->assertOk();
        $this->assertTrue($user->fresh()->is_active);
        $this->assertNotNull($app->fresh()->activated_at);
        $this->get($this->signed($app, 'document', $agreement))->assertOk();
        $this->assertSame(1, ActivityLog::where('action', 'affiliate.application.activated')->count());
        $this->actingAs($admin)->post("/admin/agents/{$user->id}/lifecycle", ['action' => 'disable', 'expected' => 'active'])->assertRedirect();
        Auth::logout();
        $this->post($this->signed($app, 'sign', $agreement), $payload)->assertUnprocessable();
        $this->assertFalse($user->fresh()->is_active);
        $this->assertSame(1, ActivityLog::where('action', 'affiliate.application.activated')->count());
    }

    public function test_archive_retains_referrals_and_private_documents_and_restore_is_inactive(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create(['role' => 'agent']);
        $code = $user->ensureReferralCode();
        $lead = Lead::create(['first_name' => 'Example', 'last_name' => 'Client', 'original_affiliate_id' => $user->id, 'agent_id' => $user->id]);
        $this->actingAs($admin)->post("/admin/agents/{$user->id}/agreement/generate")->assertRedirect();
        $agreement = AgentAgreement::sole();
        $this->post("/admin/agents/{$user->id}/lifecycle", ['action' => 'archive', 'expected' => 'active'])->assertRedirect();
        $this->get("/admin/agents/{$user->id}")->assertOk();
        $this->get('/admin/agents?account_state=archived')->assertInertia(fn ($page) => $page->where('summary.leads', 1)->where('agents.0.account_state', 'archived'));
        $this->get('/admin/agents')->assertInertia(fn ($page) => $page->where('summary.leads', 0));
        $this->get("/affiliate/register/$code")->assertNotFound();
        $this->get("/admin/agents/{$user->id}/agreement/download?agreement={$agreement->id}")->assertOk();
        $this->assertSame($user->id, $lead->fresh()->original_affiliate_id);
        $this->post("/admin/agents/{$user->id}/lifecycle", ['action' => 'restore', 'expected' => 'archived'])->assertRedirect();
        $this->assertFalse($user->fresh()->is_active);
        $this->get("/affiliate/register/$code")->assertNotFound();
        $this->post("/admin/agents/{$user->id}/lifecycle", ['action' => 'activate', 'expected' => 'disabled'])->assertRedirect();
        $this->get("/affiliate/register/$code")->assertOk();
    }

    public function test_duplicate_inputs_stay_private_and_existing_accounts_cannot_be_claimed(): void
    {
        $app = $this->application();
        $this->post('/affiliate/apply', ['name' => 'Sample', 'email' => 'sample@example.test', 'phone' => '321', 'location' => 'Canada'])->assertSessionHasErrors('consent');
        $this->post('/affiliate/apply', ['name' => 'Replacement', 'email' => $app->email, 'phone' => '321', 'location' => 'Elsewhere', 'consent' => 1])
            ->assertRedirect('/affiliate/apply')->assertSessionHas('application_submitted', true);
        $this->assertSame('Synthetic Applicant', $app->fresh()->name);
        Mail::assertQueued(AffiliateApplicationMail::class, 1);
        $this->post('/affiliate/apply/resend', ['email' => 'absent@example.test'])->assertRedirect('/affiliate/apply')->assertSessionHas('application_submitted', true);
        Mail::assertQueued(AffiliateApplicationMail::class, 1);
        $this->post('/affiliate/apply/resend', ['email' => $app->email])->assertRedirect('/affiliate/apply')->assertSessionHas('application_submitted', true);
        Mail::assertQueued(AffiliateApplicationMail::class, 2);
        $this->post($this->signed($app, 'verify'))->assertRedirect();
        $existing = User::factory()->create(['role' => 'sales', 'email' => 'APPLICANT@example.test']);
        $existing->delete();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post("/admin/agents/applications/{$app->id}/approve")->assertSessionHasErrors('application');
        $this->assertNull($app->fresh()->user_id);
        $this->assertSame('sales', $existing->fresh()->role);
        $this->assertTrue($existing->fresh()->trashed());
        $this->post("/admin/agents/applications/{$app->id}/decline")->assertRedirect();
        $this->post("/admin/agents/applications/{$app->id}/approve")->assertSessionHasErrors('application');
        $this->assertSame('Declined', $app->fresh()->status());
    }

    public function test_private_links_are_expiring_version_scoped_and_block_archive_or_changed_identity(): void
    {
        $app = $this->application();
        $admin = User::factory()->create(['role' => 'admin']);
        $user = $this->approve($app, $admin);
        $base = "/admin/agents/{$user->id}/agreement";
        $this->post("$base/generate")->assertRedirect();
        $old = AgentAgreement::sole();
        $this->post("$base/generate", ['intent' => 'draft'])->assertRedirect();
        $draft = AgentAgreement::latest('id')->firstOrFail();
        $this->assertSame($old->id, $app->fresh()->agreement_id);
        $this->get($this->signed($app, 'document', $draft))->assertNotFound();
        $this->post("$base/generate", ['draft_id' => $draft->id])->assertRedirect();
        $current = $draft->fresh();
        $this->assertSame($current->id, $app->fresh()->agreement_id);
        $this->get($this->signed($app, 'document', $old))->assertNotFound();
        $this->get(str_replace('agreement='.$old->id, 'agreement='.$current->id, $this->signed($app, 'document', $old)))->assertForbidden();
        $this->get($this->signed($app, 'document', $current, now()->subMinute()))->assertForbidden();
        $other = AffiliateApplication::create(['email' => 'other@example.test', 'uuid' => (string) \Illuminate\Support\Str::uuid(), 'consented_at' => now(), 'name' => 'Other Applicant', 'phone' => '321', 'location' => 'Canada']);
        $this->get($this->signed($other, 'document', $current))->assertNotFound();
        $current->update(['expires_on' => today()->subDay()]);
        $this->get($this->signed($app, 'document', $current))->assertUnprocessable();
        $current->update(['expires_on' => null]);
        $user->update(['email' => 'changed@example.test']);
        $this->get($this->signed($app, 'document', $current))->assertNotFound();
        $user->update(['email' => $app->email]);
        $this->delete("/admin/users/{$user->id}", ['expected' => 'awaiting_signatures'])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($this->signed($app, 'document', $current))->assertNotFound();
        $current->update(['send_requested_at' => now()]);
        (new \App\Jobs\SendAffiliateAgreement($current->id, $app->email))->handle();
        Mail::assertNotSent(AffiliateAgreementInvitation::class);
        $this->assertNotNull($current->fresh()->send_error);
        $this->post("/admin/users/{$user->id}/restore", ['expected' => 'archived'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($user->fresh()->is_active);
        $this->post("/admin/users/{$user->id}/toggle-active", ['action' => 'activate', 'expected' => 'awaiting_signatures'])->assertSessionHasErrors('user');
        $this->assertNull($user->fresh()->ensureReferralCode());
    }

    public function test_undecodable_signature_leaves_the_document_and_account_untouched(): void
    {
        $app = $this->application();
        $user = $this->approve($app, User::factory()->create(['role' => 'admin']));
        $service = app(\App\Services\AgentAgreementService::class);
        $agreement = $service->generate($user, []);
        $agreement = $service->recordCompanySignature($agreement, 'EP', self::PNG);
        $original = Storage::disk('local')->get($agreement->file_path);

        // Former one-pixel fixture has valid dimensions but undecodable pixel data.
        $invalid = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
        try {
            $service->recordAgentSignature($agreement, 'Applicant', $invalid, '127.0.0.1', null, [], $app);
            $this->fail('An unreadable image must fail signature validation.');
        } catch (\Illuminate\Validation\ValidationException $error) {
            $this->assertArrayHasKey('signature_data', $error->errors());
        }

        $this->assertNull($agreement->fresh()->agent_signed_at);
        $this->assertSame($agreement->file_path, $agreement->fresh()->file_path);
        $this->assertSame($original, Storage::disk('local')->get($agreement->file_path));
        $this->assertNull($app->fresh()->activated_at);
        $this->assertFalse($user->fresh()->is_active);
    }

    public function test_signature_image_dimensions_are_bounded_before_rendering(): void
    {
        $app = $this->application();
        $user = $this->approve($app, User::factory()->create(['role' => 'admin']));
        $this->post("/admin/agents/{$user->id}/agreement/generate")->assertRedirect();
        $agreement = AgentAgreement::sole();
        $image = imagecreatetruecolor(4097, 1);
        ob_start();
        imagepng($image);
        $data = 'data:image/png;base64,'.base64_encode(ob_get_clean());
        $this->post($this->signed($app, 'sign', $agreement), ['agreement_id' => $agreement->id, 'signer_name' => 'Demo', 'terms_accepted' => 1, 'signature_data' => $data])->assertSessionHasErrors('signature_data');
        $this->assertNull($agreement->fresh()->agent_signed_at);
    }

    public function test_queued_invitation_only_renews_after_explicit_delivery_and_never_extends_its_parent_link(): void
    {
        $app = $this->application();
        $user = $this->approve($app, User::factory()->create(['role' => 'admin']));
        $this->post("/admin/agents/{$user->id}/agreement/generate")->assertRedirect();
        $agreement = AgentAgreement::sole();
        $this->post('/affiliate/apply/resend', ['email' => $app->email])->assertRedirect();
        Mail::assertNotQueued(AffiliateApplicationMail::class, fn ($mail) => str_contains($mail->link, 'agreement='));
        $this->post("/admin/agents/{$user->id}/agreement/send?agreement={$agreement->id}")->assertRedirect();
        $this->post('/affiliate/apply/resend', ['email' => $app->email])->assertRedirect();
        Mail::assertQueued(AffiliateApplicationMail::class, fn ($mail) => str_contains($mail->link, 'agreement='.$agreement->id));
        $expires = now()->addMinutes(3);
        $response = $this->get($this->signed($app, 'status', $agreement, $expires))->assertOk();
        $sign = $response->viewData('page')['props']['agreement']['sign_url'];
        parse_str(parse_url($sign, PHP_URL_QUERY), $query);
        $this->assertSame($expires->getTimestamp(), (int) $query['expires']);
    }

    public function test_application_resend_is_rate_limited_without_disclosing_email_existence(): void
    {
        Mail::fake();
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->post('/affiliate/apply/resend', ['email' => 'synthetic@example.test'])->assertRedirect('/affiliate/apply');
        }
        $this->post('/affiliate/apply/resend', ['email' => 'synthetic@example.test'])->assertTooManyRequests();
        Mail::assertNothingQueued();
    }

    public function test_management_rejects_staff_and_non_partner_targets(): void
    {
        $app = $this->application();
        $staff = User::factory()->create(['role' => 'sales', 'portal_access' => ['admin'], 'module_permissions' => ['agents']]);
        $partner = User::factory()->create(['role' => 'agent']);
        $this->actingAs($staff)->get('/admin/agents/applications')->assertForbidden();
        $this->get('/admin/users')->assertForbidden();
        $this->post('/admin/users')->assertForbidden();
        $this->post("/admin/users/{$partner->id}")->assertForbidden();
        $this->delete("/admin/users/{$partner->id}", ['expected' => 'active'])->assertForbidden();
        $this->post("/admin/users/{$partner->id}/restore", ['expected' => 'archived'])->assertForbidden();
        $this->post("/admin/users/{$partner->id}/toggle-active", ['action' => 'disable', 'expected' => 'active'])->assertForbidden();
        $this->post("/admin/agents/applications/{$app->id}/approve")->assertForbidden();
        $this->post("/admin/agents/{$partner->id}/lifecycle", ['action' => 'archive', 'expected' => 'active'])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post("/admin/agents/{$staff->id}/lifecycle", ['action' => 'disable', 'expected' => 'active'])->assertNotFound();
        $this->assertNull($partner->fresh()->deleted_at);
        $this->assertTrue($staff->fresh()->is_active);
    }

    public function test_user_management_rejects_empty_and_replayed_transitions_across_both_surfaces(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $super = User::factory()->create(['role' => 'super_admin']);
        $partner = User::factory()->create(['role' => 'agent']);
        $code = $partner->ensureReferralCode();
        $toggle = "/admin/users/{$partner->id}/toggle-active";
        $workspace = "/admin/agents/{$partner->id}/lifecycle";
        $disable = ['action' => 'disable', 'expected' => 'active'];
        $activate = ['action' => 'activate', 'expected' => 'disabled'];
        $this->actingAs($admin)->get('/admin/users')->assertOk();
        $this->post($toggle)->assertSessionHasErrors('action');
        $this->post($toggle, ['action' => 'disable'])->assertSessionHasErrors('expected');
        $this->assertTrue($partner->fresh()->is_active);
        $this->post($toggle, $disable)->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($super)->get('/admin/users')->assertOk();
        $this->post($toggle, $disable)->assertSessionHasErrors('user');
        $this->post($workspace, $disable)->assertSessionHasErrors('user');
        $this->get("/affiliate/register/{$code}")->assertNotFound();
        $this->assertSame(1, ActivityLog::where('action', 'user.deactivated')->count());
        $this->assertSame(0, ActivityLog::where('action', 'user.activated')->count());
        $this->post($workspace, $activate)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($toggle, $activate)->assertSessionHasErrors('user');
        $this->get("/affiliate/register/{$code}")->assertOk();
        $this->delete("/admin/users/{$partner->id}", ['expected' => 'disabled'])->assertSessionHasErrors('user');
        $this->assertFalse($partner->fresh()->trashed());
        $this->assertSame(0, ActivityLog::where('action', 'user.deleted')->count());
    }

    public static function administratorRoles(): array
    {
        return [['admin'], ['super_admin']];
    }

    #[DataProvider('administratorRoles')]
    public function test_both_admin_roles_retain_staff_directory_management(string $role): void
    {
        $this->actingAs(User::factory()->create(['role' => $role]))->get('/admin/users')->assertOk();
        $staffData = ['name' => 'Example Staff', 'email' => 'staff@example.test', 'role' => 'sales', 'password' => 'TestStaffPassword8'];
        $this->post('/admin/users', $staffData)->assertRedirect()->assertSessionHasNoErrors();
        $staff = User::where('email', $staffData['email'])->firstOrFail();
        $url = "/admin/users/{$staff->id}";
        $this->post($url, ['name' => 'Updated Staff'] + $staffData)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Updated Staff', $staff->fresh()->name);
        $this->post($url.'/toggle-active', ['action' => 'disable', 'expected' => 'active'])->assertRedirect()->assertSessionHasNoErrors();
        $this->delete($url, ['expected' => 'disabled'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($staff->fresh()->trashed());
        $this->post($url.'/restore', ['expected' => 'archived'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($staff->fresh()->trashed());
        $this->assertFalse($staff->fresh()->is_active);
    }

    public static function archiveSurfaces(): array
    {
        return [['workspace', 'company'], ['directory', 'agent']];
    }

    #[DataProvider('archiveSurfaces')]
    public function test_archiving_pending_onboarding_requires_a_fresh_invitation(string $surface, string $firstSigner): void
    {
        $app = $this->application();
        $admin = User::factory()->create(['role' => 'admin']);
        $partner = $this->approve($app, $admin);
        $workspace = "/admin/agents/{$partner->id}/lifecycle";
        $directory = "/admin/users/{$partner->id}";
        $agreements = "/admin/agents/{$partner->id}/agreement";
        $this->get('/admin/users')->assertInertia(fn ($page) => $page->where('users', fn ($users) => collect($users)->firstWhere('id', $partner->id)['account_state'] === 'awaiting_signatures'));
        $this->post($agreements.'/generate')->assertRedirect();
        $old = AgentAgreement::sole();
        $payload = ['signer_name' => 'Demo', 'signature_data' => self::PNG, 'terms_accepted' => 1];
        $this->post($agreements.'/send?agreement='.$old->id)->assertRedirect();
        $oldLink = Mail::sent(AffiliateAgreementInvitation::class)->last()->privateUrl;
        $oldSign = $this->get($oldLink)->viewData('page')['props']['agreement']['sign_url'];
        if ($firstSigner === 'company') {
            $this->post($agreements.'/sign?agreement='.$old->id, $payload)->assertRedirect();
        } else {
            Auth::logout();
            $this->post($oldSign, $payload + ['agreement_id' => $old->id])->assertRedirect();
            $this->actingAs($admin);
        }
        $old->refresh();
        $archivedPdf = Storage::disk('local')->get($old->file_path);
        if ($surface === 'workspace') {
            $this->post($workspace, ['action' => 'archive', 'expected' => 'awaiting_signatures'])->assertRedirect()->assertSessionHasNoErrors();
            $this->post($workspace, ['action' => 'restore', 'expected' => 'archived'])->assertRedirect()->assertSessionHasNoErrors();
        } else {
            $this->delete($directory, ['expected' => 'awaiting_signatures'])->assertRedirect()->assertSessionHasNoErrors();
            $this->post($directory.'/restore', ['expected' => 'archived'])->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertFalse($partner->fresh()->is_active);
        $this->assertNull($app->fresh()->agreement_id);
        $this->get($oldLink)->assertNotFound();
        $this->post($oldSign, $payload + ['agreement_id' => $old->id])->assertNotFound();
        $this->post($agreements.'/sign?agreement='.$old->id, $payload)->assertUnprocessable();
        $this->post($agreements.'/send?agreement='.$old->id)->assertUnprocessable();
        $this->get($agreements.'/download?agreement='.$old->id)->assertOk();
        $this->assertSame($archivedPdf, Storage::disk('local')->get($old->fresh()->file_path));
        $this->assertNotNull($old->fresh()->{$firstSigner.'_signed_at'});
        $this->assertNull($app->fresh()->activated_at);

        $this->post($agreements.'/generate')->assertRedirect();
        $issued = $app->fresh()->agreement;
        $this->assertGreaterThan($old->version, $issued->version);
        $this->assertNull($issued->agent_signed_at);
        $this->assertNull($issued->company_signed_at);
        $this->post($agreements.'/send?agreement='.$issued->id)->assertRedirect();
        $newLink = Mail::sent(AffiliateAgreementInvitation::class)->last()->privateUrl;
        $this->assertNotSame($oldLink, $newLink);
        $this->post($agreements.'/sign?agreement='.$issued->id, $payload)->assertRedirect();
        Auth::logout();
        $sign = $this->get($newLink)->viewData('page')['props']['agreement']['sign_url'];
        $this->post($sign, $payload + ['agreement_id' => $issued->id])->assertRedirect();
        $this->assertFalse($partner->fresh()->is_active);
        $this->actingAs($admin)->post("/affiliate-partners/{$partner->id}/portal-invitation")->assertRedirect()->assertSessionHasNoErrors();
        $this->post("/admin/portal-invitations/affiliates/{$partner->id}/approve")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($partner->fresh()->is_active);
        $this->actingAs($admin)->delete($directory, ['expected' => 'awaiting_signatures'])->assertSessionHasErrors('user');
        $this->assertFalse($partner->fresh()->trashed());
        $this->delete($directory, ['expected' => 'active'])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($directory.'/restore', ['expected' => 'archived'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($issued->id, $app->fresh()->agreement_id);
        $this->assertNotNull($app->fresh()->activated_at);
        $this->assertFalse($partner->fresh()->is_active);
        $this->assertSame(1, ActivityLog::where('action', 'affiliate.application.activated')->count());
    }
}
