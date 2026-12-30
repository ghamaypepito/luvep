<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingPost;
use App\Models\Setting;
use App\Models\User;
use App\Services\Ghl\GhlConnection;
use App\Services\Ghl\GhlSocialReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class MarketingPostWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
    }

    private function draft(array $extra = []): array
    {
        return $this->postJson('/social/marketing/posts', array_merge(['campaign' => 'NZ campaign', 'service' => 'Education', 'caption' => 'Approved NZ caption', 'schedule_date' => now('Pacific/Auckland')->addDays(2)->toDateString(), 'schedule_time' => '14:30'], $extra))->assertOk()->json('post');
    }

    private function approve(array $p): array
    {
        $p = $this->postJson("/social/marketing/posts/{$p['id']}/submit", ['version' => $p['version']])->assertOk()->json('post');

        return $this->postJson("/social/marketing/posts/{$p['id']}/approve", ['version' => $p['version']])->assertOk()->json('post');
    }

    private int $writes = 0;

    private ?string $capturedMediaUrl = null;

    private function connected(string $mode = 'success'): void
    {
        Setting::set('ghl_connector.token', Crypt::encryptString('test-token'));
        Setting::set('ghl_connector.verified_at', now()->toIso8601String());
        Setting::set('ghl_connector.verified_fingerprint', hash('sha256', 'test-token'));
        Setting::set('ghl_connector.user_id', 'verified-ghl-user');
        Http::fake(function ($r) use ($mode) {
            if ($r->method() === 'GET') {
                return Http::response(['success' => true, 'results' => ['accounts' => [
                    ['id' => GhlSocialReader::ACCOUNT, 'locationId' => GhlConnection::LOCATION, 'active' => true, 'name' => 'Luv, Ep', 'platform' => 'facebook'],
                    ['id' => GhlSocialReader::CALENDAR_ACCOUNTS['instagram'], 'platform' => 'instagram', 'active' => true, 'name' => 'nz.epathways', 'isExpired' => $mode === 'expired'],
                    ['id' => 'other-account', 'platform' => 'instagram', 'active' => true],
                ]]]);
            }
            $this->writes++;
            $this->capturedMediaUrl = $r['media'][0]['url'] ?? null;
            $this->assertSame('scheduling', MarketingPost::latest('updated_at')->first()->status);
            if ($mode === 'timeout') {
                throw new \Illuminate\Http\Client\ConnectionException('secret transport');
            }

            return Http::response(['success' => true, 'results' => ['post' => ['_id' => 'remote-post', 'locationId' => $mode === 'foreign' ? 'other' : GhlConnection::LOCATION, 'accountIds' => $mode === 'instagram' ? [GhlSocialReader::CALENDAR_ACCOUNTS['instagram']] : [GhlSocialReader::ACCOUNT], 'status' => 'scheduled']]], 201);
        });
    }

    public function test_instagram_is_bound_to_approval_and_sent_only_to_the_connected_ep_account(): void
    {
        URL::forceScheme('https');
        try {
            $this->connected('instagram');
            $this->getJson('/social/ghl/accounts')->assertOk()
                ->assertJsonPath('accounts.1.calendar_platform', 'instagram')
                ->assertJsonPath('accounts.2.calendar_platform', null);
            $facebook = $this->approve($this->draft());
            $draft = $this->draft(['id' => $facebook['id'], 'version' => $facebook['version'],
                'platform' => 'instagram', 'media' => UploadedFile::fake()->image('post.jpg')]);
            $this->assertNull($draft['approved_by']);
            $this->assertSame('instagram', $draft['platform']);
            $url = '/social/marketing/posts/'.$draft['id'];
            $this->postJson($url.'/schedule', ['version' => $facebook['version']])->assertConflict();
            $post = $this->approve($draft);
            $this->postJson($url.'/schedule', ['version' => $post['version'], 'platform' => 'facebook'])->assertUnprocessable();
            $this->postJson($url.'/schedule', ['version' => $post['version']])->assertOk()->assertJsonPath('post.status', 'scheduled');
            Http::assertSent(fn ($r) => $r->method() === 'POST'
                && $r['accountIds'] === [GhlSocialReader::CALENDAR_ACCOUNTS['instagram']]
                && $r['instagramPostDetails'] === ['type' => 'post'] && ! isset($r['facebookPostDetails']));
            $this->assertSame(1, $this->writes);
            $this->get($this->capturedMediaUrl)->assertOk();
        } finally {
            URL::forceScheme(null);
        }
    }

    public function test_expired_instagram_never_falls_back_to_another_active_account(): void
    {
        URL::forceScheme('https');
        try {
            $this->connected('expired');
            $post = $this->approve($this->draft(['platform' => 'instagram', 'media' => UploadedFile::fake()->image('post.jpg')]));
            $this->postJson("/social/marketing/posts/{$post['id']}/schedule", ['version' => $post['version']])
                ->assertUnprocessable()->assertJsonValidationErrors('connection');
            $this->assertSame(0, $this->writes);
        } finally {
            URL::forceScheme(null);
        }
    }

    public function test_only_configured_platforms_are_allowed_and_instagram_requires_media_and_a_short_caption(): void
    {
        foreach (['linkedin', 'tiktok', 'other-account'] as $platform) {
            $this->postJson('/social/marketing/posts', ['platform' => $platform])->assertJsonValidationErrors('platform');
        }
        $draft = $this->draft(['platform' => 'instagram']);
        $url = "/social/marketing/posts/{$draft['id']}/submit";
        $this->postJson($url, ['version' => $draft['version']])->assertJsonValidationErrors('media');
        $edited = $this->draft(['id' => $draft['id'], 'version' => $draft['version'],
            'caption' => str_repeat('a', 2201), 'media' => UploadedFile::fake()->image('post.png')]);
        $this->assertSame('instagram', $edited['platform']);
        $this->postJson($url, ['version' => $edited['version']])->assertJsonValidationErrors('caption');
        Http::assertNothingSent();
    }

    public function test_admins_including_eireen_can_review_but_cannot_publish_and_edits_invalidate_approval(): void
    {
        foreach (['admin@example.test', 'eireen@dimmigration.co'] as $email) {
            $admin = User::factory()->create(['role' => 'admin', 'email' => $email]);
            $this->actingAs($admin);
            $p = $this->draft();
            $this->getJson('/social/marketing/posts')->assertOk()->assertJsonPath('can_approve', true)->assertJsonPath('can_publish', false);
            $p = $this->postJson("/social/marketing/posts/{$p['id']}/submit", ['version' => $p['version']])->assertOk()->json('post');
            $this->getJson("/social/marketing/posts/{$p['id']}")->assertOk()->assertJsonPath('can_approve', true)->assertJsonPath('can_publish', false);
            $p = $this->postJson("/social/marketing/posts/{$p['id']}/changes", ['version' => $p['version'], 'note' => 'Clarify the next step.'])->assertOk()->assertJsonPath('post.status', 'changes_requested')->json('post');
            $p = $this->approve($p);
            $this->assertSame($admin->id, $p['approved_by']);
            $this->assertTrue(MarketingPost::find($p['id'])->hasCurrentApproval());
            $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $p['version']])->assertForbidden();
            $this->getJson('/social/marketing/identity')->assertForbidden();
            $edited = $this->draft(['id' => $p['id'], 'version' => $p['version'], 'caption' => 'Edited caption']);
            $this->assertSame('draft', $edited['status']);
            $this->assertNull($edited['approved_by']);
            $this->assertFalse(MarketingPost::find($p['id'])->hasCurrentApproval());
        }
        Http::assertNothingSent();
    }

    public function test_social_access_alone_and_inactive_admins_cannot_review_posts(): void
    {
        $p = $this->draft();
        $p = $this->postJson("/social/marketing/posts/{$p['id']}/submit", ['version' => $p['version']])->assertOk()->json('post');
        foreach ([['role' => 'education', 'module_permissions' => ['social_marketing']], ['role' => 'lead', 'module_permissions' => ['social_marketing']], ['role' => 'admin', 'is_active' => false]] as $attributes) {
            $user = User::factory()->create($attributes);
            $this->assertFalse($user->canApproveSocialPosts());
            $this->actingAs($user);
            foreach (['approve', 'changes', 'schedule'] as $action) {
                $this->actingAs($user);
                $this->postJson("/social/marketing/posts/{$p['id']}/$action", ['version' => $p['version'], 'note' => 'Needs revisions.'])->assertForbidden();
            }
        }
        $this->assertSame('in_review', MarketingPost::find($p['id'])->status);
        Http::assertNothingSent();
    }

    public function test_granted_social_publisher_can_send_only_the_current_approved_version(): void
    {
        $this->connected();
        $publisher = User::factory()->create(['role' => 'admin', 'module_permissions' => ['social_publishing']]);
        $draft = $this->draft();
        $submitted = $this->postJson("/social/marketing/posts/{$draft['id']}/submit", ['version' => $draft['version']])->assertOk()->json('post');
        $this->actingAs($publisher);
        foreach ([$draft, $submitted] as $post) {
            $this->postJson("/social/marketing/posts/{$post['id']}/schedule", ['version' => $post['version']])->assertConflict();
        }
        Http::assertNothingSent();
        $this->getJson('/social/marketing/posts')->assertOk()->assertJsonPath('can_publish', true)->assertJsonPath('can_manage_identity', false);
        $this->getJson('/social/marketing/identity')->assertForbidden();
        $approved = $this->postJson("/social/marketing/posts/{$submitted['id']}/approve", ['version' => $submitted['version']])->assertOk()->json('post');
        $this->postJson("/social/marketing/posts/{$approved['id']}/schedule", ['version' => $submitted['version']])->assertConflict();
        $this->postJson("/social/marketing/posts/{$approved['id']}/schedule", ['version' => $approved['version'], 'caption' => 'Override'])->assertUnprocessable();
        Http::assertNothingSent();
        $this->postJson("/social/marketing/posts/{$approved['id']}/schedule", ['version' => $approved['version']])->assertOk()->assertJsonPath('post.status', 'scheduled');
        Http::assertSent(fn ($request) => $request->method() === 'POST' && ($request->data()['media'] ?? null) === []);
        $this->assertSame(1, $this->writes);
        $this->postJson("/social/marketing/posts/{$approved['id']}/schedule", ['version' => $approved['version']])->assertConflict();
        $this->assertSame(1, $this->writes);
    }

    public function test_publish_grant_does_not_imply_review_workspace_or_external_access(): void
    {
        foreach ([['role' => 'education', 'module_permissions' => ['social_publishing']], ['role' => 'lead', 'module_permissions' => ['social_marketing', 'social_publishing']], ['role' => 'admin', 'is_active' => false, 'module_permissions' => ['social_publishing']]] as $attributes) {
            $this->assertFalse(User::factory()->create($attributes)->canPublishSocialPosts());
        }
        $user = User::factory()->create(['role' => 'education', 'module_permissions' => ['social_marketing', 'social_publishing']]);
        $this->assertTrue($user->canPublishSocialPosts());
        $this->assertFalse($user->canApproveSocialPosts());
        $this->assertFalse(User::factory()->create(['role' => 'admin'])->canPublishSocialPosts());
    }

    public function test_stale_review_and_unsubmitted_approval_are_rejected(): void
    {
        $p = $this->draft();
        $this->postJson("/social/marketing/posts/{$p['id']}/approve", ['version' => $p['version']])->assertConflict();
        $submitted = $this->postJson("/social/marketing/posts/{$p['id']}/submit", ['version' => $p['version']])->assertOk()->json('post');
        $this->postJson("/social/marketing/posts/{$p['id']}/approve", ['version' => $p['version']])->assertConflict();
        $this->postJson("/social/marketing/posts/{$p['id']}/changes", ['version' => $submitted['version'], 'note' => 'Please revise'])->assertOk()->assertJsonPath('post.status', 'changes_requested')->assertJsonPath('post.review_note', 'Please revise');
    }

    public function test_schedule_only_uses_persisted_approved_content_and_fixed_destination(): void
    {
        $this->connected();
        $p = $this->approve($this->draft());
        $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $p['version'], 'caption' => 'override'])->assertUnprocessable();
        $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $p['version']])->assertOk()->assertJsonPath('post.status', 'scheduled')->assertJsonPath('post.ghl_post_id', 'remote-post');
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r->url() === 'https://services.leadconnectorhq.com/social-media-posting/'.GhlConnection::LOCATION.'/posts' && $r['summary'] === $p['caption'] && $r['status'] === 'scheduled' && $r['type'] === 'post' && $r['accountIds'] === [GhlSocialReader::ACCOUNT] && $r['userId'] === 'verified-ghl-user' && $r->hasHeader('Version', 'v3'));
        $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $p['version']])->assertConflict();
    }

    public function test_missing_identity_and_missing_or_past_timing_never_write_to_provider(): void
    {
        $p = $this->approve($this->draft());
        $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $p['version']])->assertUnprocessable();
        $this->connected();
        foreach ([['schedule_date' => null, 'schedule_time' => null], ['schedule_date' => '2020-01-01']] as $timing) {
            $p = $this->approve($this->draft($timing));
            $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $p['version']])->assertUnprocessable();
        }
        Http::assertNothingSent();
    }

    public function test_ambiguous_result_persists_reconciliation_and_cannot_be_retried_or_edited(): void
    {
        $this->connected('timeout');
        $p = $this->approve($this->draft());
        $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $p['version']])->assertStatus(502)->assertDontSee('secret transport')->assertJsonPath('post.status', 'needs_reconciliation');
        $fresh = MarketingPost::find($p['id']);
        $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $fresh->version])->assertConflict();
        $this->postJson('/social/marketing/posts', ['id' => $p['id'], 'version' => $fresh->version, 'campaign' => 'x', 'service' => 'x', 'caption' => 'changed'])->assertConflict();
        $this->assertSame(1, $this->writes);
    }

    public function test_foreign_or_unconfirmed_response_cannot_be_marked_scheduled(): void
    {
        $this->connected('foreign');
        $p = $this->approve($this->draft());
        $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $p['version']])->assertStatus(502)->assertJsonPath('post.status', 'needs_reconciliation')->assertJsonPath('post.ghl_post_id', null);
    }

    public function test_private_media_requires_current_approved_version_and_hash(): void
    {
        $p = $this->draft(['media' => UploadedFile::fake()->image('post.png', 100, 100)]);
        $row = MarketingPost::find($p['id']);
        $this->assertFalse(Storage::disk('public')->exists($row->media_path));
        $this->get($p['image_url'])->assertOk();
        $url = URL::temporarySignedRoute('marketing.media.shared', now()->addDays(4), ['id' => $p['id'], 'version' => $row->version, 'hash' => $row->media_hash]);
        $this->get($url)->assertNotFound();
        $p = $this->approve($p);
        $row->refresh();
        $url = URL::temporarySignedRoute('marketing.media.shared', now()->addDays(4), ['id' => $p['id'], 'version' => $row->version, 'hash' => $row->media_hash]);
        $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->draft(['id' => $p['id'], 'version' => $p['version']]);
        $this->get($url)->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson($p['image_url'])->assertUnauthorized();
    }

    public function test_invalid_image_urls_and_oversized_pixels_are_rejected_and_shape_is_safe(): void
    {
        $this->postJson('/social/marketing/posts', ['campaign' => 'x', 'service' => 'x', 'caption' => 'x', 'media' => 'https://example.org/a.png'])->assertUnprocessable();
        $this->postJson('/social/marketing/posts', ['campaign' => 'x', 'service' => 'x', 'caption' => 'x', 'image_url' => 'https://example.org/a.png'])->assertUnprocessable();
        $p = $this->draft();
        $this->getJson('/social/marketing/posts')->assertOk()->assertJsonPath('can_approve', true)->assertJsonPath('can_publish', true)->assertJsonPath('ghl_user_configured', false)->assertDontSee('media_path')->assertDontSee('approval_fingerprint')->assertDontSee('location_id');
        $this->postJson('/social/marketing/posts', ['campaign' => 'x', 'service' => 'x', 'caption' => 'x', 'media' => UploadedFile::fake()->image('large.png', 9000, 1)])->assertUnprocessable();
        $this->actingAs(User::factory()->create(['role' => 'sales']));
        $this->getJson('/social/marketing/posts')->assertForbidden();
    }

    public function test_missing_user_with_verified_connection_prevents_all_network_calls(): void
    {
        $this->connected();
        Setting::set('ghl_connector.user_id', '');
        $p = $this->approve($this->draft());
        $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $p['version']])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_invalid_scheduling_identity_never_reaches_provider(): void
    {
        $this->connected();
        Setting::set('ghl_connector.user_id', 'arbitrary user / overrides');
        $p = $this->approve($this->draft());
        $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $p['version']])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_changed_approval_fingerprint_and_other_location_are_not_usable(): void
    {
        $p = $this->approve($this->draft());
        MarketingPost::find($p['id'])->update(['caption' => 'Bypassed edit']);
        $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $p['version']])->assertConflict();
        MarketingPost::find($p['id'])->update(['location_id' => 'other']);
        $this->getJson('/social/marketing/posts')->assertOk()->assertJsonCount(0, 'posts');
        $this->getJson("/social/marketing/posts/{$p['id']}/media")->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_media_scheduling_sends_signed_approved_file_and_nz_time_as_utc(): void
    {
        URL::forceScheme('https');
        try {
            $this->connected();
            $p = $this->approve($this->draft(['media' => UploadedFile::fake()->image('post.jpg', 80, 80), 'schedule_date' => now('Pacific/Auckland')->addDays(2)->toDateString()]));
            $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $p['version']])->assertOk();
            Http::assertSent(function ($r) use ($p) {
                if ($r->method() !== 'POST') {
                    return false;
                }
                $this->assertSame('image/jpeg', $r['media'][0]['type']);
                $this->assertSame($p['scheduled_at'], $r['scheduleDate']);
                $url = $r['media'][0]['url'];
                $this->assertStringStartsWith('https://', $url);
                parse_str(parse_url($url, PHP_URL_QUERY), $query);
                $this->assertGreaterThan(strtotime($p['scheduled_at']) + 29 * 86400, (int) $query['expires']);
                $this->get($url)->assertOk();

                return true;
            });
        } finally {
            URL::forceScheme(null);
        }
    }

    public function test_spoofed_image_mime_and_unsigned_public_access_are_rejected(): void
    {
        $this->postJson('/social/marketing/posts', ['campaign' => 'x', 'service' => 'x', 'caption' => 'x',
            'media' => UploadedFile::fake()->createWithContent('fake.png', '<svg onload="alert(1)"></svg>')])->assertUnprocessable();
        $p = $this->draft(['media' => UploadedFile::fake()->image('post.png', 80, 80)]);
        $this->get('/social/marketing/media/'.$p['id'])->assertForbidden();
    }

    public function test_timeout_keeps_approved_media_available_for_deferred_provider_fetch_and_forbids_retry(): void
    {
        URL::forceScheme('https');
        try {
            $this->connected('timeout');
            $p = $this->approve($this->draft(['media' => UploadedFile::fake()->image('approved.png', 80, 80)]));
            $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $p['version']])
                ->assertStatus(502)->assertJsonPath('post.status', 'needs_reconciliation');
            $this->assertNotNull($this->capturedMediaUrl);
            $post = MarketingPost::findOrFail($p['id']);
            $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $post->version])->assertConflict();
            $this->assertSame(1, $this->writes);
            $this->app['auth']->forgetGuards();
            $response = $this->get($this->capturedMediaUrl)->assertOk()->assertHeader('Content-Type', 'image/png');
            $this->assertSame(Storage::disk('local')->get($post->media_path), $response->streamedContent());
        } finally {
            URL::forceScheme(null);
        }
    }

    public function test_calendar_fields_preserve_legacy_approval_and_send_the_saved_first_comment(): void
    {
        $this->connected();
        $p = $this->approve($this->draft());
        $row = MarketingPost::find($p['id']);
        $legacy = hash('sha256', json_encode([$row->campaign, $row->service, $row->caption, $row->media_hash, $row->media_mime, $row->location_id, $row->account_id, $row->scheduled_at?->utc()->toIso8601String()], JSON_THROW_ON_ERROR));
        $this->assertSame($legacy, $row->approval_fingerprint);
        $p = $this->approve($this->draft(['id' => $p['id'], 'version' => $p['version'], 'first_comment' => '0', 'schedule_timezone' => 'Asia/Manila', 'schedule_date' => now('Asia/Manila')->addDays(2)->toDateString(), 'schedule_time' => '09:00']));
        $this->assertSame('09:00', $p['calendar_time']);
        $this->assertSame('0', $p['first_comment']);
        $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $p['version']])->assertOk();
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r['followUpComment'] === '0' && $r['type'] === 'post');
    }

    public function test_reel_requires_one_mp4_and_private_video_is_sent_with_the_correct_type(): void
    {
        $p = $this->draft(['post_type' => 'reel']);
        $this->postJson("/social/marketing/posts/{$p['id']}/submit", ['version' => $p['version']])->assertUnprocessable()->assertJsonValidationErrors('media');
        MarketingPost::query()->delete();
        URL::forceScheme('https');
        $this->connected();
        $video = UploadedFile::fake()->createWithContent('clip.mp4', hex2bin('000000186674797069736f6d0000000069736f6d69736f32'));
        $p = $this->approve($this->draft(['post_type' => 'reel', 'media' => $video]));
        $this->assertNull($p['image_url']);
        $this->assertNotNull($p['media_url']);
        $this->get($p['media_url'], ['Range' => 'bytes=0-9'])->assertStatus(206)->assertHeader('Content-Type', 'video/mp4')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $p['version']])->assertOk();
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r['type'] === 'reel' && $r['facebookPostDetails']['type'] === 'reel' && $r['media'][0]['type'] === 'video/mp4');
        $this->get($this->capturedMediaUrl)->assertOk();
    }

    public function test_story_refuses_text_and_oversize_images_but_schedules_valid_media(): void
    {
        $p = $this->draft(['post_type' => 'story', 'caption' => 'Not supported', 'media' => UploadedFile::fake()->image('story.png')]);
        $this->postJson("/social/marketing/posts/{$p['id']}/submit", ['version' => $p['version']])->assertUnprocessable()->assertJsonValidationErrors('caption');
        $image = UploadedFile::fake()->image('original.png', 20, 20);
        $large = UploadedFile::fake()->createWithContent('story.png', file_get_contents($image->getRealPath()).str_repeat('x', 4 * 1024 * 1024));
        $p = $this->draft(['post_type' => 'story', 'caption' => '', 'media' => $large]);
        $this->postJson("/social/marketing/posts/{$p['id']}/submit", ['version' => $p['version']])->assertUnprocessable()->assertJsonValidationErrors('media');
        MarketingPost::query()->delete();
        URL::forceScheme('https');
        $this->connected();
        $p = $this->approve($this->draft(['post_type' => 'story', 'caption' => '', 'media' => UploadedFile::fake()->image('valid.png')]));
        $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $p['version']])->assertOk();
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r['type'] === 'story' && $r['summary'] === '');
    }

    public function test_post_now_approves_intent_and_keeps_the_private_media_approval_after_capture(): void
    {
        URL::forceScheme('https');
        $this->connected();
        $p = $this->approve($this->draft(['publish_now' => true, 'media' => UploadedFile::fake()->image('approved.png')]));
        $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $p['version']])->assertOk();
        $row = MarketingPost::find($p['id']);
        $this->assertTrue($row->hasCurrentApproval());
        $this->assertEqualsWithDelta(now()->addMinutes(2)->timestamp, $row->scheduled_at->timestamp, 2);
        $this->get($this->capturedMediaUrl)->assertOk();
        $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $row->version])->assertConflict();
        $this->assertSame(1, $this->writes);
    }

    public function test_calendar_show_and_new_fields_keep_authorization_and_media_limits(): void
    {
        $p = $this->draft(['first_comment' => 'Saved comment']);
        $this->getJson("/social/marketing/posts/{$p['id']}")->assertOk()->assertJsonPath('post.first_comment', 'Saved comment')->assertDontSee('approval_fingerprint');
        $this->postJson('/social/marketing/posts', ['campaign' => 'x', 'service' => 'x', 'caption' => 'x', 'media' => UploadedFile::fake()->create('large.mp4', 51200, 'video/mp4')])->assertUnprocessable();
        $this->actingAs(User::factory()->create(['role' => 'sales']));
        $this->getJson("/social/marketing/posts/{$p['id']}")->assertForbidden();
    }

    public function test_new_delivery_fields_are_bound_to_approval_before_any_provider_read(): void
    {
        foreach ([['post_type' => 'reel'], ['first_comment' => 'Changed after approval'], ['publish_now' => true]] as $tamper) {
            $p = $this->approve($this->draft(['first_comment' => 'Approved original comment']));
            MarketingPost::whereKey($p['id'])->update($tamper);
            $this->postJson("/social/marketing/posts/{$p['id']}/schedule", ['version' => $p['version']])->assertConflict();
        }
        Http::assertNothingSent();
    }
}
