<?php

namespace Tests\Feature\Marketing;

use App\Models\CreativeRequest;
use App\Models\EditorialArticle;
use App\Models\EmailCampaign;
use App\Models\LeadTask;
use App\Models\MarketingPost;
use App\Models\User;
use App\Services\Ghl\GhlConnection;
use App\Services\Ghl\GhlSocialReader;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarketingDashboardTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/portal/marketing/dashboard';

    private function member(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_active' => true, 'module_permissions' => ['marketing_portal']]);
    }

    public function test_access_requires_admin_and_module_without_granting_publishing(): void
    {
        $this->get(self::URL)->assertRedirect();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]))->get(self::URL)->assertForbidden();
        $staff = User::factory()->create(['role' => 'education', 'is_active' => true, 'module_permissions' => ['marketing_portal', 'social_marketing']]);
        $this->actingAs($staff)->get(self::URL)->assertForbidden();
        $this->actingAs($this->member())->get(self::URL)->assertOk()->assertInertia(fn ($page) => $page
            ->component('portal/marketing/Dashboard')->where('canPublishArticles', false)
            ->where('canPublishSocialPosts', false)->has('tasks', 0)->has('campaigns', 0));
    }

    public function test_personal_work_includes_coassigned_tasks_and_excludes_completed_and_other_users_campaigns(): void
    {
        $me = $this->member();
        $other = $this->member();
        $base = ['title' => 'Task', 'assignee_id' => $other->id, 'created_by' => $other->id, 'department' => 'marketing'];
        LeadTask::create($base);
        LeadTask::create(['assignee_id' => $me->id, 'completed' => true] + $base);
        $shared = LeadTask::create(['additional_assignee_ids' => [$me->id]] + $base);
        $mine = LeadTask::create(['assignee_id' => $me->id] + $base);
        foreach ([[$me, 'email'], [$other, 'email'], [$me, 'sms']] as [$creator, $channel]) {
            EmailCampaign::create(['name' => 'Campaign', 'created_by' => $creator->id, 'subject' => 'Title',
                'body' => 'Private', 'channel' => $channel, 'scheduled_at' => now()->addDay(), 'status' => 'scheduled']);
        }
        $this->actingAs($me)->get(self::URL)->assertInertia(fn ($page) => $page
            ->has('tasks', 2)->where('tasks.0.id', $shared->id)->where('tasks.1.id', $mine->id)
            ->has('campaigns', 1)->missing('campaigns.0.body')->has('schedule', 1)->where('schedule.0.kind', 'email'));
        $this->from(self::URL)->patch('/api/tasks/'.$mine->id, ['status' => 'completed'])->assertRedirect(self::URL);
        $this->get(self::URL)->assertInertia(fn ($page) => $page->has('tasks', 1));
    }

    public function test_creative_queue_shows_all_visible_pending_requests_by_deadline_and_updates_the_existing_task(): void
    {
        $owner = $this->member();
        $sender = $this->member();
        $today = CarbonImmutable::today('Asia/Manila');
        $make = function (string $ref, array $fields = [], ?string $deadline = null) use ($owner, $sender) {
            $task = LeadTask::create($fields + [
                'title' => $ref, 'created_by' => $sender->id, 'assignee_id' => $owner->id,
                'status' => 'not_started', 'category' => 'Creative request', 'department' => 'admin',
            ]);

            return CreativeRequest::create(['request_ref' => $ref, 'lead_task_id' => $task->id,
                'brief' => ['deadline' => $deadline, 'timezone' => 'Asia/Manila', 'types' => ['Digital media']]]);
        };

        $make('CR-UNDATED', ['status' => 'in_review']);
        $make('CR-LATER', ['assignee_id' => $sender->id], $today->addMonth()->toDateString());
        $urgent = $make('CR-URGENT', ['due_at' => $today->subDay()->utc()], $today->addDay()->toDateString());
        $make('CR-DONE', ['status' => 'completed']);
        $make('CR-DELETED')->delete();
        $make('CR-ARCHIVED')->task->delete();

        $this->actingAs($owner)->get(self::URL)->assertInertia(fn ($page) => $page
            ->has('creativeRequests', 3)->where('creativeRequests.0.id', $urgent->id)
            ->where('creativeRequests.0.deadline', $today->subDay()->toDateString())
            ->where('creativeRequests.0.can_manage', true)->missing('creativeRequests.0.brief')
            ->where('creativeRequests.1.deadline', $today->addMonth()->toDateString())
            ->where('creativeRequests.2.deadline', null));

        $url = '/creative-requests/'.$urgent->id.'/status';
        $this->from(self::URL)->post($url, ['expected_status' => 'not_started', 'status' => 'in_progress'])
            ->assertRedirect(self::URL)->assertSessionHasNoErrors();
        $this->post($url, ['expected_status' => 'not_started', 'status' => 'completed'])->assertSessionHasErrors('status');
        $this->assertSame('in_progress', $urgent->task->status);
        $this->post($url, ['expected_status' => 'in_progress', 'status' => 'completed'])->assertRedirect(self::URL);
        $this->assertSame($owner->id, $urgent->task->fresh()->completed_by);
        $this->get(self::URL)->assertInertia(fn ($page) => $page->has('creativeRequests', 2)
            ->where('tasks', fn ($tasks) => ! $tasks->contains('id', $urgent->lead_task_id)));
    }


    public function test_calendar_uses_manila_dates_and_only_the_configured_social_account(): void
    {
        $me = $this->member();
        $date = CarbonImmutable::today('Asia/Manila');
        $post = ['campaign' => 'Welcome', 'service' => 'Education', 'created_by' => $me->id, 'caption' => 'Copy',
            'status' => 'in_review', 'account_id' => GhlSocialReader::ACCOUNT, 'location_id' => GhlConnection::LOCATION,
            'scheduled_at' => $date->utc(), 'media_path' => 'private.jpg'];
        MarketingPost::create($post);
        MarketingPost::create(['account_id' => 'unrelated'] + $post);
        MarketingPost::create(['location_id' => 'other'] + $post);
        EditorialArticle::create(['title' => 'Next week', 'slug' => 'next-week', 'status' => 'in_review',
            'planned_date' => $date->addWeek()->toDateString()]);
        $this->actingAs($me)->get(self::URL)->assertInertia(fn ($page) => $page->has('reviews', 2)
            ->has('schedule', 1)->where('schedule.0.time', '00:00')->where('schedule.0.date', $date->toDateString())
            ->missing('schedule.0.media_path')->missing('schedule.0.caption'));
        $this->get(self::URL.'?week=1')->assertInertia(fn ($page) => $page->has('schedule', 1)->where('schedule.0.kind', 'article'));
        $this->getJson(self::URL.'?week=invalid')->assertUnprocessable();
    }
}
