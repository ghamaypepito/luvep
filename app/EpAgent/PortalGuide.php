<?php

namespace App\EpAgent;

use App\Models\LeadTask;
use App\Models\SystemTicket;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Private guide replies store reference keys, never a copy of privileged guide content. */
final class PortalGuide
{
    private array $pages;

    private array $guides;

    public function __construct(private readonly User $actor, private readonly Conversation $conversation)
    {
        $portal = $conversation->portal;
        $workflows = require resource_path('help/workflows.php');
        $this->pages = $workflows[$portal] + $workflows['common'];
        if ($actor->isAdmin()) {
            $this->pages += $workflows['admin'];
        }
        $this->guides = [];
        if ($actor->canAccessHelpCenter()) {
            foreach ((require resource_path('help/guides.php'))['guides'] as $guide) {
                if ($actor->isAdmin() || ! $guide['admin_only']) {
                    $this->guides[$guide['id']] = $guide;
                }
            }
        }
    }

    private function words(string $text): array
    {
        $tokens = preg_split('/[^\pL\pN]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);
        $ignore = explode(' ', 'a an the show can do does did how what is where i we me for my our please to of at in on about it you your and or should could would are with from this that need help find get add create open use check see go have give want change update view portal luvep ep');

        return array_unique(array_map(fn ($word) => strlen($word) > 4 ? preg_replace('/(?<!s)s$/', '', $word) : $word, array_diff($tokens, $ignore)));
    }

    public function lookup(string $question): string
    {
        $words = $this->words($question);
        $score = fn (string $text) => count(array_intersect($words, $this->words($text)));
        $pages = [];
        foreach ($this->pages as $key => [$title, $tags]) {
            $matches = $score($title.' '.$tags);
            if ($matches) {
                $pages[$key] = $matches * 10 + $score($title);
            }
        }
        arsort($pages);
        $page = array_key_first($pages);
        $guides = [];
        foreach ($this->guides as $id => $guide) {
            $matches = $score(implode(' ', [$guide['title'], $guide['description'], $guide['keywords'], ...$guide['topics']]));
            if ($matches) {
                $guides[$id] = $matches * 10 + $score($guide['title']) + 3 * (int) in_array($this->conversation->portal, $guide['departments'], true);
            }
        }
        arsort($guides);
        $guide = array_key_first($guides);
        $topic = null;
        if ($guide !== null) {
            $topics = array_map($score, $this->guides[$guide]['topics']);
            $topic = max($topics) ? array_search(max($topics), $topics, true) : null;
        }

        return json_encode(['page' => $page, 'guide' => $guide, 'topic' => $this->guides[$guide]['topics'][$topic] ?? null,
            'article' => $this->article($words),
            'work' => $page === 'tasks' ? $this->work() : null], JSON_THROW_ON_ERROR);
    }

    // Look only at reviewed publication fields, never ticket descriptions or conversations.
    private function article(array $words): ?int
    {
        $terms = array_slice(array_values(array_filter($words, fn ($word) => mb_strlen($word) >= 4)), 0, 6);
        if (! $this->actor->isAdmin() || ! $terms) {
            return null;
        }
        $query = SystemTicket::whereNotNull('documentation_published_at');
        foreach ($terms as $term) {
            $query->where('documentation_title', 'like', '%'.$term.'%');
        }

        return $query->latest('documentation_published_at')->value('id');
    }

    public function replies(Collection $messages): Collection
    {
        $references = $messages->where('role', 'guide')
            ->mapWithKeys(fn ($row) => [$row->id => json_decode($row->content, true, flags: JSON_THROW_ON_ERROR)]);
        $ids = $references->pluck('article')->filter();
        $articles = $this->actor->isAdmin() && $ids->isNotEmpty()
            ? SystemTicket::whereNotNull('documentation_published_at')->whereIn('id', $ids)
                ->get(['id', 'documentation_title', 'documentation_body'])->keyBy('id')
            : collect();

        $taskIds = $references->pluck('work')->filter();
        $tasks = $taskIds->isEmpty() ? collect() : $this->assignments()
            ->whereIn('id', $taskIds)->get(['id', 'title', 'due_at', 'priority'])->keyBy('id');
        $last = $messages->last();
        $canExplain = $this->actor->isAdmin() && ! $this->conversation->archived_at
            && $last?->role === 'guide' && OpenAiGuide::enabled()
            && ! \Illuminate\Support\Facades\DB::table('ep_runs')->where('actor_id', $this->actor->id)
                ->where('idempotency_key', 'explain:'.$last->id)->exists();

        return $messages->map(function ($row) use ($references, $articles, $last, $canExplain, $tasks) {
            if ($row->role !== 'guide') {
                return $row;
            }
            $data = $references[$row->id];
            if ($data['page'] === 'tasks') {
                $data['work'] = $this->suggestion($data['work'], $tasks->get($data['work']));
            }
            $row = $this->present($row, $data, $canExplain && $row === $last);
            if ($article = $articles->get($data['article'] ?? null)) {
                if (! $data['page'] && ! $data['guide']) {
                    $row->content = 'I found a published support guide for this question.';
                }
                $row->article = ['title' => $article->documentation_title, 'excerpt' => Str::limit($article->documentation_body, 600)];
            }

            return $row;
        });
    }

    private function assignments(): Builder
    {
        return LeadTask::assignedTo($this->actor->id)
            ->where('department', $this->conversation->portal)
            ->when($this->conversation->lead_id, fn ($q, $id) => $q->where(fn ($linked) => $linked
                ->where('lead_id', $id)->orWhereJsonContains('additional_lead_ids', (int) $id)
                ->orWhereJsonContains('additional_lead_ids', (string) $id)))
            ->where('completed', false)->where('status', '!=', 'completed')
            ->where(fn ($q) => $q->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()));
    }

    private function work(): ?int
    {
        $now = now();

        return $this->assignments()
            ->orderByRaw('CASE WHEN due_at < ? THEN 0 WHEN due_at <= ? THEN 1 ELSE 2 END', [$now, $now->copy()->endOfDay()])
            ->orderByRaw("CASE priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END")
            ->orderByRaw('due_at IS NULL')->orderBy('due_at')->orderBy('id')
            ->value('id');
    }

    private function suggestion(?int $id, ?LeadTask $task): string
    {
        if ($id && ! $task) {
            return 'That task is no longer in your open queue. Ask again for your next assignment.';
        }
        $scope = $this->conversation->lead_id ? 'this record' : ucfirst($this->conversation->portal);
        if (! $task) {
            return "No open, unsnoozed assignments found for {$scope}. Check Notifications for recent changes.";
        }
        $when = $task->due_at ? ($task->due_at->lt(now()) ? 'overdue since ' : 'due ').$task->due_at->format('j M, H:i T') : 'without a deadline';
        $priority = in_array($task->priority, LeadTask::PRIORITIES, true) ? $task->priority : 'normal';

        return "Start with “{$task->title}”. This {$priority}-priority task for {$scope} is {$when}. Check the latest comment, then confirm the next step or flag a blocker.";
    }

    // Only fixed, currently authorized help text can accompany the explicitly submitted question.
    public function source(array $data): string
    {
        $page = $this->pages[$data['page']] ?? null;
        $guide = $this->guides[$data['guide']] ?? null;
        $topic = $guide && in_array($data['topic'], $guide['topics'], true) ? $data['topic'] : null;

        return implode("\n", array_filter([$page[0] ?? null, $page[2] ?? null, $guide['title'] ?? null, $guide['description'] ?? null, $topic]));
    }

    private function present(object $message, array $data, bool $canExplain): object
    {
        $page = $this->pages[$data['page']] ?? null;
        $guide = $this->guides[$data['guide']] ?? null;
        $links = [];
        $lines = [];
        if ($page) {
            $key = $data['page'];
            $url = str_starts_with($key, '/') ? $key : '/portal/'.$this->conversation->portal.'/'.$key;
            $lines[] = $page[0]."\n".($data['work'] ?? $page[2]);
            $links[] = ['label' => $page[0], 'url' => $url];
        }
        if ($guide) {
            $topic = in_array($data['topic'], $guide['topics'], true) ? $data['topic'] : null;
            if (! $page) {
                $lines[] = $guide['description'];
            }
            if ($topic) {
                $lines[] = "In the guide, look for “{$topic}”.";
            }
            $links[] = ['label' => $guide['title'], 'url' => $guide['url']];
        }
        if (! $lines) {
            $lines[] = 'I couldn’t match this to an available workflow. Try a page name or a task such as “Find my reports”.';
            if ($this->actor->canAccessHelpCenter()) {
                $links[] = ['label' => 'Browse Help Center', 'url' => '/help-center'];
            }
        }
        $message->role = 'assistant';
        $message->content = implode("\n\n", $lines);
        $message->links = $links;
        $source = $this->source($data);
        if ($this->actor->isAdmin() && $source && isset($data['draft']) && hash('sha256', $source) === $data['source_digest']) {
            $message->draft = $data['draft'];
        } elseif ($canExplain && $source && ! isset($data['draft'])) {
            $message->can_explain = true;
        }

        return $message;
    }
}
