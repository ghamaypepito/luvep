<?php

namespace Tests\Feature\MediaDrive;

use App\Mail\MediaDriveCode;
use App\Models\Lead;
use App\Models\MediaChallenge;
use App\Models\MediaFile;
use App\Models\MediaShare;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SharingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withCredentials();
        Storage::fake('local');
        Mail::fake();
        Cache::flush();
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        if ($cookie = $response->getCookie(config('session.cookie'))) {
            $this->withCookie(config('session.cookie'), $cookie->getValue());
        }

        return $response;
    }

    private function share(string $permission = 'editor'): array
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $lead = Lead::create(['first_name' => 'Private', 'last_name' => 'Client', 'email' => 'invited@example.test']);
        $root = $this->postJson('/media-drive/api/folders', ['client_type' => 'lead', 'client_id' => $lead->id, 'name' => 'Private client name'])->assertCreated()->json('folder.id');
        $child = $this->postJson('/media-drive/api/folders', ['parent_id' => $root, 'name' => 'Shared documents'])->assertCreated()->json('folder.id');
        $outside = $this->postJson('/media-drive/api/folders', ['parent_id' => $root, 'name' => 'Internal only'])->assertCreated()->json('folder.id');
        $file = $this->postJson("/media-drive/api/folders/{$child}/files", ['upload_key' => (string) Str::uuid(), 'file' => UploadedFile::fake()->create('shared.pdf', 5, 'application/pdf')])->assertCreated()->json('file.id');
        $secret = $this->postJson("/media-drive/api/folders/{$outside}/files", ['upload_key' => (string) Str::uuid(), 'file' => UploadedFile::fake()->create('internal.pdf', 5, 'application/pdf')])->assertCreated()->json('file.id');
        $share = $this->postJson("/media-drive/api/folders/{$child}/shares", ['email' => 'INVITED@example.test', 'permission' => $permission, 'expires_in_days' => 30])->assertCreated()->json('share');

        return [$share, $root, $child, $outside, $file, $secret, $lead];
    }

    private function base(array $share): string
    {
        return parse_url($share['url'], PHP_URL_PATH);
    }

    private function code(array $share): string
    {
        $this->postJson($this->base($share).'/code', ['email' => 'invited@example.test'])->assertOk();

        return Mail::sent(MediaDriveCode::class)->last()->code;
    }

    private function verify(array $share): void
    {
        $code = $this->code($share);
        $this->postJson($this->base($share).'/verify', ['code' => $code])->assertOk();
    }

    public function test_unverified_links_do_not_expose_client_files_or_internal_details(): void
    {
        [$share,$root,$child,$outside,$file] = $this->share();
        $base = $this->base($share);
        Mail::assertNothingSent();
        $this->get($base)->assertOk()->assertInertia(fn (Assert $p) => $p->component('media/Shared', false)->where('verified', false)->missing('folder')->missing('files')->missing('email'));
        $this->getJson($base.'/contents')->assertForbidden();
        $this->get($base.'/files/'.$file)->assertForbidden();
        $this->postJson($base.'/code', ['email' => 'wrong@example.test'])->assertOk();
        Mail::assertNothingSent();
        $db = MediaShare::findOrFail($share['id']);
        $raw = $db->getRawOriginal();
        $this->assertSame('invited@example.test', $db->email);
        $this->assertNotSame($db->token, $raw['token']);
        $this->assertSame(hash('sha256', $db->token), $raw['token_hash']);
    }

    public function test_viewer_can_only_read_verified_subtree_and_never_upload_or_manage_sharing(): void
    {
        [$share,$root,$child,$outside,$file,$secret] = $this->share('viewer');
        $base = $this->base($share);
        $this->verify($share);
        $this->getJson($base.'/contents')->assertOk()->assertJsonPath('permission', 'viewer')->assertJsonPath('folder.id', $child)->assertJsonCount(1, 'files.data')->assertJsonMissing(['name' => 'Private client name'])->assertJsonMissing(['name' => 'Internal only']);
        $this->get($base.'/files/'.$file)->assertDownload('shared.pdf');
        $this->get($base.'/files/'.$secret)->assertNotFound();
        $this->getJson($base.'/contents?folder_id='.$root)->assertNotFound();
        $this->postJson($base.'/folders/'.$child.'/files', ['upload_key' => (string) Str::uuid(), 'file' => UploadedFile::fake()->create('blocked.pdf', 5, 'application/pdf')])->assertForbidden();
        $this->assertDatabaseCount('media_files', 2);
    }

    public function test_moves_preserve_share_boundaries_and_reject_mixed_batches_atomically(): void
    {
        [$share, $root, $child, $outside, $file, $secret] = $this->share('viewer');
        $nested = $this->postJson('/media-drive/api/folders', ['parent_id' => $child, 'name' => 'Passports'])->assertCreated()->json('folder.id');
        $this->patchJson("/media-drive/api/folders/{$nested}/files/move", ['file_ids' => [$file, $secret]])->assertUnprocessable();
        $this->assertSame($child, MediaFile::findOrFail($file)->folder_id);
        $this->assertSame($outside, MediaFile::findOrFail($secret)->folder_id);
        $this->patchJson("/media-drive/api/folders/{$outside}/files/move", ['file_ids' => [$file]])->assertUnprocessable();
        $this->patchJson("/media-drive/api/folders/{$nested}/files/move", ['file_ids' => [$file]])->assertOk()->assertJsonPath('moved', 1);
        $this->patchJson("/media-drive/api/files/{$file}", ['name' => 'Family passport.pdf'])->assertOk();
        $otherLead = Lead::create(['first_name' => 'Another', 'last_name' => 'Client']);
        $foreign = $this->postJson('/media-drive/api/folders', ['client_type' => 'lead', 'client_id' => $otherLead->id, 'name' => 'Another client'])->assertCreated()->json('folder.id');
        $this->patchJson("/media-drive/api/folders/{$foreign}/files/move", ['file_ids' => [$file]])->assertUnprocessable();
        $this->actingAs(User::factory()->create(['role' => 'lead']));
        $this->patchJson("/media-drive/api/files/{$file}", ['name' => 'Blocked.pdf'])->assertForbidden();
        $this->patchJson("/media-drive/api/folders/{$root}/files/move", ['file_ids' => [$file]])->assertForbidden();
        $this->verify($share);
        $base = $this->base($share);
        $this->getJson("{$base}/contents?folder_id={$nested}&search=Family%20passport")->assertOk()->assertJsonPath('files.data.0.id', $file);
        $this->get("{$base}/files/{$file}")->assertDownload('Family passport.pdf');
        $this->get("{$base}/files/{$secret}")->assertNotFound();
    }

    public function test_editor_uploads_are_awaiting_review_and_only_in_the_shared_subtree(): void
    {
        [$share,$root,$child,$outside] = $this->share();
        $base = $this->base($share);
        $this->verify($share);
        $data = ['upload_key' => (string) Str::uuid(), 'file' => UploadedFile::fake()->create('client.pdf', 5, 'application/pdf')];
        $this->postJson($base.'/folders/'.$outside.'/files', $data)->assertNotFound();
        $file = $this->postJson($base.'/folders/'.$child.'/files', $data)->assertCreated()->assertJsonPath('file.status', 'Submitted')->json('file');
        $this->assertSame($share['id'], MediaFile::findOrFail($file['id'])->uploaded_share_id);
        $this->postJson($base.'/folders/'.$child.'/files', $data)->assertOk()->assertJsonPath('file.id', $file['id']);
        $this->assertDatabaseCount('media_files', 3);
    }

    public function test_codes_are_hashed_one_use_and_bound_to_the_requesting_session(): void
    {
        [$share] = $this->share();
        $base = $this->base($share);
        $code = $this->code($share);
        $challenge = MediaChallenge::sole();
        $this->assertNotSame($code, $challenge->code_hash);
        $this->app['session']->invalidate();
        $this->defaultCookies = [];
        $this->withSession(['media_challenges' => [$share['id'] => $challenge->id]]);
        $this->postJson($base.'/verify', ['code' => $code])->assertUnprocessable();
        $this->assertNull($challenge->fresh()->used_at);
    }

    public function test_five_wrong_attempts_cannot_be_reset_by_replaying_a_correct_code(): void
    {
        [$share] = $this->share();
        $base = $this->base($share);
        $code = $this->code($share);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson($base.'/verify', ['code' => $code === '000000' ? '111111' : '000000'])->assertUnprocessable();
        }
        $this->assertSame(5, MediaChallenge::sole()->attempts);
        $this->postJson($base.'/verify', ['code' => $code])->assertUnprocessable();
        $this->getJson($base.'/contents')->assertForbidden();
    }

    public function test_resend_has_cooldown_hourly_limit_and_invalidates_the_previous_code(): void
    {
        [$share] = $this->share();
        $base = $this->base($share);
        $old = $this->code($share);
        $this->postJson($base.'/code', ['email' => 'invited@example.test'])->assertStatus(429);
        $this->travel(61)->seconds();
        $new = $this->code($share);
        $this->assertSame(2, MediaChallenge::count());
        $this->postJson($base.'/verify', ['code' => $old])->assertUnprocessable();
        $this->postJson($base.'/verify', ['code' => $new])->assertOk();
        $this->postJson($base.'/verify', ['code' => $new])->assertUnprocessable();
        $this->travel(61)->seconds();
        $this->code($share);
        $this->travel(61)->seconds();
        $this->postJson($base.'/code', ['email' => 'invited@example.test'])->assertStatus(429);
    }

    public function test_expired_code_and_expired_verified_session_require_a_new_code(): void
    {
        [$share] = $this->share();
        $base = $this->base($share);
        $code = $this->code($share);
        $this->travel(11)->minutes();
        $this->postJson($base.'/verify', ['code' => $code])->assertUnprocessable();
        $this->verify($share);
        $this->travel(61)->minutes();
        $this->getJson($base.'/contents')->assertForbidden();
    }

    public function test_revoke_and_access_changes_invalidate_every_verified_action_immediately(): void
    {
        [$share,$root,$child,$outside,$file] = $this->share();
        $base = $this->base($share);
        $this->verify($share);
        $this->patchJson('/media-drive/api/shares/'.$share['id'], ['email' => 'invited@example.test', 'permission' => 'viewer', 'expires_in_days' => 30])->assertOk();
        $this->getJson($base.'/contents')->assertForbidden();
        $this->get($base.'/files/'.$file)->assertForbidden();
        $this->travel(61)->seconds();
        $this->verify($share);
        $this->getJson($base.'/contents')->assertJsonPath('permission', 'viewer');
        $this->deleteJson('/media-drive/api/shares/'.$share['id'])->assertOk();
        $this->get($base)->assertStatus(410);
        $this->get($base.'/files/'.$file)->assertStatus(410);
    }

    public function test_expired_or_deleted_owner_links_stop_working_and_agents_cannot_create_shares(): void
    {
        [$share,$root,$child,$outside,$file,$secret,$lead] = $this->share();
        $base = $this->base($share);
        $this->verify($share);
        $lead->delete();
        $this->get($base)->assertStatus(410);
        $lead->restore();
        MediaShare::findOrFail($share['id'])->update(['expires_at' => now()->subSecond()]);
        $this->get($base.'/files/'.$file)->assertStatus(410);
        $agent = User::factory()->create(['role' => 'agent']);
        $lead->update(['agent_id' => $agent->id]);
        $this->actingAs($agent)->postJson('/media-drive/api/folders/'.$child.'/shares', ['email' => 'x@example.test', 'permission' => 'viewer', 'expires_in_days' => 30])->assertForbidden();
    }

    public function test_role_changed_during_staging_cannot_commit_an_editor_upload(): void
    {
        [$share,$root,$child] = $this->share();
        $base = $this->base($share);
        $this->verify($share);
        $model = MediaShare::findOrFail($share['id']);
        $model->update(['permission' => 'viewer', 'version' => $model->version + 1]);
        $this->postJson($base.'/folders/'.$child.'/files', ['upload_key' => (string) Str::uuid(), 'file' => UploadedFile::fake()->create('late.pdf', 5, 'application/pdf')])->assertForbidden();
        $this->assertDatabaseCount('media_files', 2);
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    public function test_email_delivery_failure_cannot_leave_a_usable_code_or_false_success(): void
    {
        [$share] = $this->share();
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Synthetic delivery failure'));
        $this->postJson($this->base($share).'/code', ['email' => 'invited@example.test'])->assertStatus(503);
        $this->assertDatabaseCount('media_challenges', 0);
        $this->getJson($this->base($share).'/contents')->assertForbidden();
    }

    public function test_a_successful_resend_replaces_codes_in_other_sessions(): void
    {
        [$share] = $this->share();
        $model = MediaShare::findOrFail($share['id']);
        $sharing = app(\App\Services\MediaDrive\Sharing::class);
        $requests = [];
        foreach (['first', 'second'] as $name) {
            $request = \Illuminate\Http\Request::create('/');
            $session = new \Illuminate\Session\Store($name, new \Illuminate\Session\ArraySessionHandler(120));
            $session->start();
            $request->setLaravelSession($session);
            $requests[] = $request;
        }
        $sharing->requestCode($requests[0], $model, 'invited@example.test');
        $old = Mail::sent(MediaDriveCode::class)->last()->code;
        $this->travel(61)->seconds();
        $sharing->requestCode($requests[1], $model, 'invited@example.test');
        $new = Mail::sent(MediaDriveCode::class)->last()->code;
        try {
            $sharing->verify($requests[0], $model, $old);
            $this->fail('A replaced code must not grant access.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('code', $e->errors());
        }
        $this->assertFalse($sharing->verified($requests[0], $model));
        $sharing->verify($requests[1], $model, $new);
        $this->assertTrue($sharing->verified($requests[1], $model));
    }

    public function test_verified_reads_are_audited_and_forbidden_reads_are_not(): void
    {
        [$share,$root,$child,$outside,$file,$secret] = $this->share();
        $base = $this->base($share);
        $this->verify($share);
        $this->getJson($base.'/contents')->assertOk();
        $this->get($base.'/files/'.$file.'?inline=1')->assertOk();
        $this->get($base.'/files/'.$file)->assertOk();
        foreach (['folder_opened', 'file_previewed', 'file_downloaded'] as $kind) {
            $this->assertDatabaseHas('media_events', ['folder_id' => $child, 'share_id' => $share['id'], 'user_id' => null, 'kind' => $kind]);
        }
        $before = \App\Models\MediaEvent::count();
        $this->get($base.'/files/'.$secret)->assertNotFound();
        $this->assertSame($before, \App\Models\MediaEvent::count());
    }

    public function test_failed_verification_audit_cannot_leave_a_verified_session(): void
    {
        [$share] = $this->share();
        $model = MediaShare::findOrFail($share['id']);
        $sharing = app(\App\Services\MediaDrive\Sharing::class);
        $request = \Illuminate\Http\Request::create('/');
        $session = new \Illuminate\Session\Store('audit-failure', new \Illuminate\Session\ArraySessionHandler(120));
        $session->start();
        $request->setLaravelSession($session);
        $sharing->requestCode($request, $model, 'invited@example.test');
        $code = Mail::sent(MediaDriveCode::class)->last()->code;
        \App\Models\MediaEvent::creating(function ($event) {
            if ($event->kind === 'email_verified') {
                throw new \RuntimeException('Synthetic audit failure');
            }
        });
        try {
            $sharing->verify($request, $model, $code);
            $this->fail('Expected audit failure.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Synthetic audit failure', $e->getMessage());
        } finally {
            \App\Models\MediaEvent::flushEventListeners();
        }
        $this->assertFalse($sharing->verified($request, $model));
        $this->assertNull(MediaChallenge::sole()->used_at);
    }
}
