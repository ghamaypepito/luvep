<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PersonalCalendarTask;
use App\Models\PersonalCalendarGoogleConnection;
use App\Services\PersonalTaskGoogleCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

class PersonalCalendarController extends Controller
{
    public function index(Request $request, PersonalTaskGoogleCalendar $google): Response
    {
        $tasks = $this->ownedTasks($request);
        $today = CarbonImmutable::today(PersonalCalendarTask::TIMEZONE);
        $dates = $request->validate([
            'month' => ['sometimes', 'required', 'date_format:Y-m'],
            'day' => ['sometimes', 'required', 'date_format:Y-m-d'],
        ]);
        $selected = $dates['day'] ?? null;
        $month = $dates['month'] ?? ($selected ? substr($selected, 0, 7) : $today->format('Y-m'));
        $start = CarbonImmutable::createFromFormat('!Y-m', $month, PersonalCalendarTask::TIMEZONE);

        return inertia('admin/PersonalCalendar', [
            'month' => $month,
            'today' => $today->toDateString(),
            'day' => $selected,
            'googleCalendar' => [
                'available' => $google->configured(),
                'connected' => PersonalCalendarGoogleConnection::whereKey($request->user()->id)->exists(),
            ],
            'tasks' => (clone $tasks)->whereBetween('due_on', [$start->toDateString(), $start->endOfMonth()->toDateString()])->get(['id', 'title', 'due_on', 'completed_at']),
            'agenda' => $tasks->whereNull('completed_at')->where('due_on', '<=', $today->toDateString())->get(['id', 'title', 'due_on', 'completed_at']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $tasks = $this->ownedTasks($request);
        $task = $tasks->create([
            ...$request->validate(['title' => ['required', 'string', 'max:200'], 'due_on' => ['required', 'date_format:Y-m-d']]),
            'user_id' => $request->user()->id,
        ]);

        return $this->calendar($task);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $task = $this->ownedTasks($request)->findOrFail($id);
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:200'],
            'due_on' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'completed' => ['sometimes', 'required', 'boolean'],
        ]);
        if (array_key_exists('completed', $data)) {
            $task->completed_at = $data['completed'] ? ($task->completed_at ?? now()) : null;
        }
        unset($data['completed']);
        $task->fill($data)->save();

        return $data === [] ? back() : $this->calendar($task);
    }

    private function calendar(PersonalCalendarTask $task): RedirectResponse
    {
        return to_route('admin.personal-calendar.index', ['day' => $task->due_on]);
    }

    private function ownedTasks(Request $request): Builder
    {
        abort_if($request->attributes->has('user_view_target'), 403);

        return PersonalCalendarTask::where('user_id', $request->user()->id)->orderBy('due_on')->orderBy('id');
    }
}
