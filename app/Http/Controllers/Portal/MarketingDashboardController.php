<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\CreativeRequest;
use App\Models\EditorialArticle;
use App\Models\EmailCampaign;
use App\Models\Event;
use App\Models\LeadTask;
use App\Models\MarketingPost;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class MarketingDashboardController extends Controller
{
    private const ZONE = 'Asia/Manila';

    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        $today = CarbonImmutable::today(self::ZONE);
        $week = $request->validate(['week' => 'sometimes|integer|between:-520,520'])['week'] ?? 0;
        $start = $today->addWeeks((int) $week);
        $end = $start->addDays(6)->endOfDay();
        $dates = [$start->toDateString(), $end->toDateString()];
        $times = [$start->utc(), $end->utc()];

        // Planned dates on articles are Manila calendar dates, not UTC timestamps.
        $posts = MarketingPost::forContentCalendar()
            ->whereBetween('scheduled_at', $times)
            ->get(['id', 'campaign', 'account_id', 'scheduled_at', 'status', 'media_path', 'media_mime'])
            ->map(fn ($post) => [
                'kind' => 'social', 'platform' => $post->platform(), 'id' => $post->id, 'title' => $post->campaign,
                'status' => $post->status, 'date' => $post->scheduled_at->setTimezone(self::ZONE)->toDateString(),
                'time' => $post->scheduled_at->setTimezone(self::ZONE)->format('H:i'),
                'image' => $post->media_path && str_starts_with($post->media_mime ?? '', 'image/')
                    ? route('marketing.posts.media', $post->id) : null,
            ]);
        $articles = EditorialArticle::whereBetween('planned_date', $dates)
            ->get(['id', 'title', 'planned_date as date', 'image_url as image', 'status'])
            ->map(fn ($article) => ['kind' => 'article', ...$article->toArray()]);

        $mine = EmailCampaign::where('channel', EmailCampaign::CHANNEL_EMAIL)->where('created_by', $user->id);
        $emails = (clone $mine)->whereBetween('scheduled_at', $times)
            ->where('status', '!=', EmailCampaign::STATUS_CANCELED)
            ->get(['id', 'name', 'scheduled_at', 'status'])
            ->map(fn ($email) => [
                'kind' => 'email', 'id' => $email->id, 'title' => $email->name, 'status' => $email->status,
                'date' => $email->scheduled_at->copy()->timezone(self::ZONE)->toDateString(),
                'time' => $email->scheduled_at->copy()->timezone(self::ZONE)->format('H:i'),
            ]);

        return Inertia::render('portal/marketing/Dashboard', [
            'today' => $today->toDateString(),
            'week' => (int) $week,
            'start' => $dates[0],
            'schedule' => $posts->concat($articles)->concat($emails)->sortBy(fn ($item) => $item['date'].($item['time'] ?? '24:00'))->values(),
            'reviews' => fn () => MarketingPost::forContentCalendar()->where('status', 'in_review')
                ->oldest('updated_at')->get(['id', 'account_id', 'campaign as title'])->map(fn ($post) => ['kind' => 'social', 'platform' => $post->platform(), 'id' => $post->id, 'title' => $post->title])
                ->concat(EditorialArticle::where('status', 'in_review')->oldest('updated_at')
                    ->get(['id', 'title'])->map(fn ($article) => ['kind' => 'article', ...$article->toArray()])),
            'campaigns' => fn () => $mine->latest('updated_at')->limit(5)
                ->get(['id', 'name', 'status', 'total_recipients', 'sent_count', 'failed_count', 'scheduled_at']),
            'events' => fn () => Event::whereDate('date_from', '>=', $today->toDateString())
                ->where('status', 'upcoming')->orderBy('date_from')->limit(4)
                ->get(['id', 'name', 'date_from', 'location'])->map(fn ($event) => [
                    'id' => $event->id, 'name' => $event->name,
                    'date' => $event->date_from->toDateString(), 'location' => $event->location,
                ]),
            'creativeRequests' => fn () => CreativeRequest::visibleTo($user)
                ->whereHas('task', fn ($task) => $task->withoutTrashed()->where('completed', false))
                ->with(['task:id,title,status,due_at,created_by,assignee_id,additional_assignee_ids', 'task.creator:id,name', 'task.assignee:id,name'])
                ->oldest('id')->get(['id', 'request_ref', 'lead_task_id', 'brief'])
                ->map(fn (CreativeRequest $creative) => [
                    'id' => $creative->id, 'request_ref' => $creative->request_ref,
                    'title' => $creative->task->title, 'status' => $creative->task->status,
                    'deadline' => $creative->deadline(), 'submitter' => $creative->task->creator?->name,
                    'assignee' => $creative->task->assignee?->name, 'can_manage' => $creative->canManage($user),
                ])->sortBy(fn ($item) => $item['deadline'] ?? '9999-12-31')->values(),
            'tasks' => fn () => LeadTask::assignedTo($user->id)->where('completed', false)
                ->with(['assignee:id,name,avatar_path', 'creator:id,name,avatar_path', 'lead:id,lead_id,first_name,last_name', 'attachments'])
                ->orderByRaw('due_at IS NULL')->orderBy('due_at')->orderBy('id')
                ->get(['id', 'title', 'due_at', 'priority', 'department', 'status', 'type', 'description',
                    'category', 'note', 'progress', 'tags', 'assignee_id', 'additional_assignee_ids',
                    'lead_id', 'additional_lead_ids', 'created_by'])
                ->map(function (LeadTask $task) {
                    $data = $task->toArray();
                    if ($lead = $task->lead) {
                        $data['lead'] = ['id' => $lead->id, 'lead_id' => $lead->lead_id,
                            'name' => trim($lead->first_name.' '.$lead->last_name)];
                    }
                    $data['attachments'] = $task->attachments->map->only(['id', 'url', 'is_image', 'original_filename', 'mime_type', 'size']);

                    return $data;
                }),
            'staffOptions' => fn () => User::where('is_active', true)->whereIn('role', config('hr.internal_roles'))
                ->orderBy('name')->get(['id', 'name', 'role', 'avatar_path']),
            'canApproveArticles' => $user->canApproveArticles(),
            'canPublishArticles' => $user->canPublishArticles(),
            'canApproveSocialPosts' => $user->canApproveSocialPosts(),
            'canPublishSocialPosts' => $user->canPublishSocialPosts(),
        ]);
    }
}
