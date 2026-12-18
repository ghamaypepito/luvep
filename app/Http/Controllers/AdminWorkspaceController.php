<?php

namespace App\Http\Controllers;

use App\Models\LeadTask;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AdminWorkspaceController extends Controller
{
    private const STATES = ['todo' => 'not_started', 'progress' => 'in_progress', 'review' => 'in_review', 'done' => 'completed'];

    private const PARENTS = ['company' => [], 'project' => ['company'], 'subproject' => ['project', 'subproject'], 'task' => ['project', 'subproject'], 'subtask' => ['task']];

    private const TABLE = 'admin_task_workspace';

    private function authorizeAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user->is_active && $user->isAdmin(), 403);

        return $user;
    }

    private function people()
    {
        return User::whereNotIn('role', ['lead', 'revoked_lead'])->where('is_active', true)
            ->pluck('name', 'id')->map(fn ($name, $id) => "$name (#$id)");
    }

    private function version(LeadTask $task): string
    {
        return hash('sha256', json_encode($task->getAttributes(), JSON_THROW_ON_ERROR));
    }

    public function show(Request $request)
    {
        $user = $this->authorizeAdmin($request);
        $people = $this->people();
        $state = DB::table(self::TABLE)->where('key', 'tree')->first();
        $tree = json_decode($state->payload, true, 512, JSON_THROW_ON_ERROR);
        $keys = [];
        $meta = $tree;
        foreach ($tree as $key => $row) {
            if (isset($row['taskId'])) {
                $keys[$row['taskId']] = $key;
                $tree[$key] = null;
            }
        }
        // Unorganized Classic tasks are virtual children of General. Reading never changes them.
        foreach (LeadTask::latest('id')->cursor() as $task) {
            $key = $keys[$task->id] ?? 'task-'.$task->id;
            $tree[$key] = [
                'type' => 'task', 'taskId' => $task->id, 'version' => $this->version($task),
                'name' => $task->title, 'description' => $task->description ?? '',
                'completedAt' => $task->completed_at?->getTimestampMs(), 'priority' => ucfirst(in_array($task->priority, LeadTask::PRIORITIES, true) ? $task->priority : 'normal'), 'due' => $task->due_at?->format('Y-m-d') ?? '',
                'status' => $task->completed ? 'done' : (array_search($task->status, self::STATES, true) ?: 'todo'),
                'owner' => $task->assignee_id ? ($people[$task->assignee_id] ?? 'Inactive staff #'.$task->assignee_id) : 'Unassigned',
                'coOwners' => $task->additional_assignee_ids ?? [],
            ] + ($meta[$key] ?? ['parent' => 'inbox']);
        }
        $rows = [];
        foreach ($tree as $key => $row) {
            if (! $row || ($row['type'] === 'subtask' && ! isset($tree[$row['parent']]))) {
                continue;
            }
            $rows[] = ['id' => $key] + $row;
        }

        return response()->json(['records' => $rows, 'revision' => $state->revision, 'staff' => $people->values(),
            'me' => $people[$user->id], 'userId' => $user->id, 'csrf' => csrf_token()])->header('Cache-Control', 'private, no-store');
    }

    public function files(Request $request, LeadTask $task)
    {
        $this->authorizeAdmin($request);
        if ($request->isMethod('post')) {
            $request->validate(['attachments' => 'required|array|size:1', 'attachments.*' => \App\Support\UploadValidation::taskAttachment()]);
            $result = app(TaskController::class)->attach($request, $task->id);
            abort_if($result->getSession()->has('errors'), 422, 'Upload failed.');
        }

        return response()->json($task->attachments()->get()->map(fn ($file) => [
            'name' => $file->original_filename, 'url' => $file->url,
        ]))->header('Cache-Control', 'private, no-store');
    }

    public function layout(Request $request)
    {
        $user = $this->authorizeAdmin($request);
        $data = $request->validate(['layout' => 'required|in:classic,workspace']);
        DB::table(self::TABLE)->updateOrInsert(['key' => 'layout-'.$user->id], ['payload' => $data['layout']]);

        return response()->noContent();
    }

    public function save(Request $request, TaskController $controller)
    {
        $user = $this->authorizeAdmin($request);
        $input = $request->validate([
            'revision' => 'required|integer', 'changes' => 'present|array|max:2500', 'changes.*' => 'array', 'order' => 'sometimes|array|max:50000',
            'order.*' => 'string|max:50',
        ]);

        return DB::transaction(function () use ($input, $user, $controller) {
            $state = DB::table(self::TABLE)->where('key', 'tree')->lockForUpdate()->first();
            abort_if((int) $state->revision !== (int) $input['revision'], 409, 'Workspace changed. Reload before editing.');
            $tree = json_decode($state->payload, true, 512, JSON_THROW_ON_ERROR);
            $people = $this->people();
            $versions = [];
            $ids = [];
            foreach ($input['changes'] as $change) {
                $data = Validator::make($change, [
                    'id' => ['required', 'string', 'regex:/^(?:task-[1-9][0-9]*|luvep|inbox|[a-f0-9-]{36})$/'],
                    'type' => 'required|in:company,project,subproject,task,subtask',
                    'parent' => 'sometimes|required|string|max:50', 'name' => 'required|string|max:255',
                    'description' => 'nullable|string|max:10000', 'archived' => 'sometimes|boolean',
                    'status' => 'required_if:type,task,subtask|in:todo,progress,review,done',
                    'priority' => 'required_if:type,task,subtask|in:Low,Normal,High,Urgent',
                    'resumeStatus' => 'sometimes|in:todo,progress,review', 'due' => 'nullable|date_format:Y-m-d',
                    'owner' => 'nullable|string|max:500', 'domain' => ['nullable', 'regex:/^[a-z0-9-]{1,63}$/'],
                    'domainStatus' => 'nullable|in:pending,active,unconfigured',
                    'activity' => 'sometimes|array|max:500', 'activity.*' => 'array:text,at', 'activity.*.text' => 'required|string|max:1000', 'activity.*.at' => 'required|numeric',
                    'updates' => 'sometimes|array|max:500', 'updates.*' => 'array:text,author,at', 'updates.*.text' => 'required|string|max:4000', 'updates.*.at' => 'required|numeric',
                    'updates.*.author' => 'nullable|string|max:500',
                    'version' => 'nullable|string', 'fields' => 'sometimes|array', 'fields.*' => 'in:name,description,owner,priority,due,status',
                ])->validate();
                $key = $data['id'];
                $type = $data['type'];
                $old = $tree[$key] ?? null;
                abort_if($old && $old['type'] !== $type, 422);
                abort_if(str_starts_with($key, 'task-') && $type !== 'task', 422);
                abort_if(! $old && ! str_starts_with($key, 'task-') && ! Str::isUuid($key), 422);
                $entry = Arr::except($data, ['id', 'version', 'fields']);
                if (isset($entry['updates'])) {
                    $prior = $old['updates'] ?? [];
                    if (count($entry['updates']) > count($prior)) {
                        $entry['updates'] = [['text' => $entry['updates'][0]['text'], 'author' => $people[$user->id], 'at' => now()->getTimestampMs()], ...$prior];
                    } else {
                        $entry['updates'] = $prior;
                    }
                }
                if ($type === 'task') {
                    $id = $old['taskId'] ?? (str_starts_with($key, 'task-') ? (int) substr($key, 5) : null);
                    if ($id) {
                        $task = LeadTask::lockForUpdate()->findOrFail($id);
                        abort_if($this->version($task) !== ($data['version'] ?? null), 409, 'This task changed in Classic. Reload before editing.');
                    } else {
                        $task = LeadTask::create(['title' => $data['name'], 'created_by' => $user->id, 'department' => 'admin',
                            'type' => 'internal', 'category' => 'Workspace', 'status' => 'not_started']);
                    }
                    $values = ['name' => ['title', $data['name']], 'description' => ['description', $data['description'] ?? null],
                        'status' => ['status', self::STATES[$data['status']]], 'priority' => ['priority', strtolower($data['priority'])],
                        'due' => ['due_at', empty($data['due']) ? null : $data['due'].' '.($task->due_at?->format('H:i:s') ?? '00:00:00')]];
                    $patch = [];
                    foreach ($id ? ($data['fields'] ?? []) : [...array_keys($values), 'owner'] as $field) {
                        if ($field === 'owner') {
                            $owner = $data['owner'] ?? 'Unassigned';
                            $assignee = $owner === 'Unassigned' ? null : $people->search($owner, true);
                            abort_if($assignee === false, 422, 'Select an active staff member.');
                            $patch['assignee_id'] = $assignee;
                        } else {
                            [$column,$value] = $values[$field];
                            $patch[$column] = $value;
                        }
                    }
                    if ($patch) {
                        // Use the same authorization, validation, completion and notification logic as Classic.
                        $edit = Request::create('/api/tasks/'.$task->id, 'PATCH', $patch);
                        $edit->setUserResolver(fn () => $user);
                        $result = $controller->update($edit, $task->id);
                        abort_if($result->getSession()->has('errors'), 422, 'Task update failed.');
                    }
                    $ids[$key] = $task->id;
                    $versions[$key] = $this->version($task->refresh());
                    $entry = Arr::only($entry, ['type', 'parent', 'archived', 'activity', 'resumeStatus', 'updates']);
                    $entry['taskId'] = $task->id;
                }
                $tree[$key] = $entry;
            }

            $domains = [];
            foreach ($tree as $key => $node) {
                if ($node['type'] === 'company') {
                    abort_if(isset($node['parent']), 422);
                } else {
                    $parent = $node['parent'] ?? '';
                    $parentType = $tree[$parent]['type'] ?? null;
                    if (! $parentType && preg_match('/^task-([1-9][0-9]*)$/', $parent, $m) && LeadTask::find($m[1])) {
                        $parentType = 'task';
                    }
                    abort_unless(in_array($parentType, self::PARENTS[$node['type']], true), 422, 'Invalid destination.');
                    $visited = [$key => true];
                    while (isset($tree[$parent])) {
                        abort_if(isset($visited[$parent]), 422, 'Circular project hierarchy.');
                        $visited[$parent] = true;
                        $parent = $tree[$parent]['parent'] ?? '';
                    }
                }
                if (! empty($node['domain'])) {
                    abort_if(isset($domains[$node['domain']]), 422, 'Subdomain already assigned.');
                    $domains[$node['domain']] = true;
                }
            }
            $known = array_flip(array_column($tree, 'taskId'));
            $ordered = [];
            foreach ($input['order'] ?? [] as $key) {
                if (isset($tree[$key])) {
                    $ordered[$key] = $tree[$key];
                } elseif (preg_match('/^task-([1-9][0-9]*)$/', $key, $m) && ! isset($known[(int) $m[1]])) {
                    $ordered[$key] = ['type' => 'task', 'parent' => 'inbox', 'taskId' => (int) $m[1]];
                }
            }
            DB::table(self::TABLE)->where('key', 'tree')->update(['payload' => json_encode($ordered + $tree,JSON_THROW_ON_ERROR), 'revision' => $state->revision + 1]);

            return response()->json(['revision' => $state->revision + 1, 'versions' => $versions, 'ids' => $ids]);
        });
    }
}
