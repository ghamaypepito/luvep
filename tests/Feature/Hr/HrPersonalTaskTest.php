<?php

namespace Tests\Feature\Hr;

use App\Models\DtrEntry;
use App\Models\DtrSetting;
use App\Models\HrEmployee;
use App\Models\User;
use App\Services\Hr\DtrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class HrPersonalTaskTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $source = 'live'): array
    {
        config(['hr.enabled' => true]);
        Storage::fake('local');
        $user = User::factory()->create(['role' => 'sales']);
        $employee = HrEmployee::create(['user_id' => $user->id, 'status' => 'active']);
        DtrSetting::create(['user_id' => $user->id, 'timezone' => 'Asia/Manila']);
        $entry = DtrEntry::create(['user_id' => $user->id, 'work_date' => '2026-12-10', 'tasks' => []]);
        $entry->forceFill(['time_source' => $source, 'hr_status' => 'draft', 'hr_version' => 1])->save();

        return [$user, $employee, $entry];
    }

    private function report(DtrEntry $entry, array $tasks): array
    {
        return ['work_date' => $entry->work_date->toDateString(), 'expected_version' => $entry->hr_version, 'tasks' => $tasks];
    }

    public function test_carries_only_latest_personal_incomplete_work_and_never_changes_history(): void
    {
        [$user,, $entry] = $this->fixture();
        $entry->update(['tasks' => [
            ['task' => 'Open', 'status' => 'in_progress', 'category' => 'client', 'reference' => 'A', 'start' => '08:00', 'end' => '09:00', 'seconds' => 3600, 'origin_date' => '2026-12-01', 'subtasks' => [['title' => 'Done', 'completed' => true], ['title' => 'Remaining', 'completed' => false]]],
            ['task' => 'Finished', 'status' => 'done'],
            ['task' => 'Finished with follow up', 'status' => 'done', 'pending' => 'Call client'],
            ['task' => 'Closed follow up', 'status' => 'done', 'pending' => 'Skip', 'pending_done' => true],
        ]]);
        DtrEntry::create(['user_id' => $user->id, 'work_date' => '2026-12-09', 'tasks' => [['task' => 'Stale', 'status' => 'todo']]]);
        $other = User::factory()->create();
        DtrEntry::create(['user_id' => $other->id, 'work_date' => '2026-12-11', 'tasks' => [['task' => 'Private', 'status' => 'todo']]]);
        $before = $entry->fresh()->tasks;
        $tasks = app(DtrService::class)->carryForwardTasks($user->id, '2026-12-14');
        $this->assertSame(['Open', 'Call client'], array_column($tasks, 'task'));
        $this->assertSame('todo', $tasks[0]['status']);
        $this->assertSame('', $tasks[0]['start']);
        $this->assertSame('', $tasks[0]['end']);
        $this->assertSame(0, $tasks[0]['seconds']);
        $this->assertSame('2026-12-01', $tasks[0]['origin_date']);
        $this->assertSame([['title' => 'Remaining', 'completed' => false]], $tasks[0]['subtasks']);
        $this->assertSame('2026-12-10', $tasks[1]['origin_date']);
        $this->assertSame($before, $entry->fresh()->tasks);
        $this->assertCount(3, DtrEntry::all());
    }

    public function test_subtask_changes_save_with_version_and_preserve_origin_metadata(): void
    {
        [$user,, $entry] = $this->fixture();
        $task = ['task' => 'Plan', 'status' => 'todo', 'origin_date' => '2026-12-01', 'subtasks' => [['title' => 'Call', 'completed' => false]]];
        $entry->update(['tasks' => [$task]]);
        $task['subtasks'][0]['completed'] = true;
        $saved = app(DtrService::class)->saveReport($user, $entry, $this->report($entry, [$task]));
        $this->assertTrue($saved->tasks[0]['subtasks'][0]['completed']);
        $this->assertSame('2026-12-01', $saved->tasks[0]['origin_date']);
        $this->assertSame(2, $saved->hr_version);
    }

    public function test_rejects_done_parent_with_unfinished_subtask(): void
    {
        [$user,, $entry] = $this->fixture();
        $this->expectException(ValidationException::class);
        app(DtrService::class)->saveReport($user, $entry, $this->report($entry, [['task' => 'Plan', 'status' => 'done', 'subtasks' => [['title' => 'Call', 'completed' => false]]]]));
    }

    public function test_historical_subtasks_cannot_be_deleted_or_changed(): void
    {
        [$user,, $entry] = $this->fixture('legacy');
        $task = ['task' => 'Old', 'status' => 'todo', 'subtasks' => [['title' => 'Call', 'completed' => false]]];
        $entry->update(['tasks' => [$task]]);
        unset($task['subtasks']);
        $this->expectException(ValidationException::class);
        app(DtrService::class)->saveReport($user, $entry, $this->report($entry, [$task]));
    }

    public function test_rejects_invalid_subtask_payloads_and_origin_dates(): void
    {
        [$user,, $entry] = $this->fixture();
        foreach ([['subtasks' => array_fill(0, 51, ['title' => 'Call', 'completed' => false])], ['subtasks' => [['title' => str_repeat('x', 501), 'completed' => false]]], ['subtasks' => [['title' => 'Call', 'completed' => 'no']]], ['origin_date' => '2026-02-31']] as $invalid) {
            try {
                app(DtrService::class)->saveReport($user, $entry, $this->report($entry, [['task' => 'Plan', 'status' => 'todo', ...$invalid]]));
                $this->fail('Invalid task data saved');
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
        }
    }

    public function test_latest_empty_day_does_not_resurrect_older_tasks_and_bad_origin_falls_back(): void
    {
        [$user,, $entry] = $this->fixture();
        $entry->update(['tasks' => [['task' => 'Plan', 'status' => 'todo', 'origin_date' => '2026-02-31']]]);
        $service = app(DtrService::class);
        $this->assertSame('2026-12-10', $service->carryForwardTasks($user->id, '2026-12-14')[0]['origin_date']);
        DtrEntry::create(['user_id' => $user->id, 'work_date' => '2026-12-11', 'tasks' => []]);
        $this->assertSame([], $service->carryForwardTasks($user->id, '2026-12-14'));
        $this->assertSame([], $service->carryForwardTasks($user->id, '2026-12-01'));
    }

    public function test_inconsistent_legacy_done_parent_retains_unfinished_children(): void
    {
        [$user,, $entry] = $this->fixture();
        $entry->update(['tasks' => [['task' => 'Follow up', 'status' => 'done', 'subtasks' => [['title' => 'Call', 'completed' => false], ['title' => 'Email', 'completed' => true]]]]]);
        $tasks = app(DtrService::class)->carryForwardTasks($user->id, '2026-12-14');
        $this->assertSame('todo', $tasks[0]['status']);
        $this->assertSame([['title' => 'Call', 'completed' => false]], $tasks[0]['subtasks']);
        $this->assertSame('done', $entry->fresh()->tasks[0]['status']);
    }

    public function test_unchanged_visible_tasks_preserve_stored_metadata_and_version(): void
    {
        [$user,, $entry] = $this->fixture();
        $task = ['task' => 'Plan', 'status' => 'todo', 'origin_date' => '2026-12-01', 'seconds' => 123, 'custom_legacy_key' => 'Keep', 'subtasks' => [['title' => 'Call', 'completed' => false]]];
        $entry->update(['tasks' => [$task]]);
        $submitted = $task;
        unset($submitted['custom_legacy_key'], $submitted['seconds'], $submitted['origin_date']);
        $saved = app(DtrService::class)->saveReport($user, $entry, $this->report($entry, [$submitted]));
        $this->assertSame($task, $saved->tasks[0]);
        $this->assertSame(1, $saved->hr_version);
    }

    public function test_imported_done_task_without_recorded_task_times_can_submit_unchanged(): void
    {
        [$user,, $entry] = $this->fixture();
        $original = ['task' => 'Legacy completed work', 'status' => 'done', 'start' => '', 'end' => '', 'seconds' => 0, 'pending' => 'Call tomorrow', 'legacy_clock_task_id' => (string) \Illuminate\Support\Str::uuid()];
        $entry->forceFill(['tasks' => [$original], 'time_out' => '17:00', 'work_location' => 'Office'])->save();
        $saved = app(DtrService::class)->submit($user, $entry, $entry->hr_version);
        $this->assertSame('submitted', $saved->hr_status);
        $this->assertSame($original, $saved->tasks[0]);
    }

    public function test_connected_normalized_carry_task_can_save_with_other_task_changes(): void
    {
        [$user,, $entry] = $this->fixture();
        $original = ['task' => 'Legacy work', 'status' => 'carried_over', 'pending' => 'Call', 'legacy_clock_task_id' => (string) \Illuminate\Support\Str::uuid()];
        $entry->update(['tasks' => [$original]]);
        $tasks = [$original, ['task' => 'New plan', 'status' => 'todo']];
        $saved = app(DtrService::class)->saveReport($user, $entry, $this->report($entry, $tasks));
        $this->assertSame($original, $saved->tasks[0]);
        $this->assertSame('New plan', $saved->tasks[1]['task']);
    }

    public function test_completed_legacy_pending_does_not_resurrect_completed_task(): void
    {
        [$user,, $entry] = $this->fixture();
        foreach (['carry', 'carried_over'] as $status) {
            $entry->update(['tasks' => [['task' => 'Finished', 'status' => $status, 'pending' => 'Call', 'pending_done' => true]]]);
            $this->assertSame([], app(DtrService::class)->carryForwardTasks($user->id, '2026-12-14'));
        }
    }

    public function test_changed_imported_work_loses_timing_exemption_before_submission(): void
    {
        [$user,, $entry] = $this->fixture();
        $original = ['task' => 'Legacy completed work', 'status' => 'done', 'legacy_clock_task_id' => (string) \Illuminate\Support\Str::uuid()];
        $entry->forceFill(['tasks' => [$original], 'time_out' => '17:00', 'work_location' => 'Office'])->save();
        $changed = [...$original, 'task' => 'Changed work'];
        $saved = app(DtrService::class)->saveReport($user, $entry, $this->report($entry, [$changed]));
        $this->assertArrayNotHasKey('legacy_clock_task_id', $saved->tasks[0]);
        $this->expectException(ValidationException::class);
        app(DtrService::class)->submit($user, $saved, $saved->hr_version);
    }

    public function test_forged_and_duplicate_import_markers_cannot_gain_timing_exemption(): void
    {
        [$user,, $entry] = $this->fixture();
        $original = ['task' => 'Legacy completed work', 'status' => 'done', 'legacy_clock_task_id' => (string) \Illuminate\Support\Str::uuid()];
        $entry->update(['tasks' => [$original]]);
        foreach ([[$original, $original], [[...$original, 'legacy_clock_task_id' => (string) \Illuminate\Support\Str::uuid()]]] as $tasks) {
            try {
                app(DtrService::class)->saveReport($user, $entry, $this->report($entry, $tasks));
                $this->fail('Untrusted import marker saved');
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
        }
    }

    public function test_printable_record_includes_subtask_completion_and_escaped_text(): void
    {
        [$user,,$entry] = $this->fixture();
        $entry->update(['tasks' => [['task' => 'Parent work', 'status' => 'todo', 'subtasks' => [['title' => 'Call <script>unsafe</script>', 'completed' => false], ['title' => 'Prepared checklist', 'completed' => true]]]]]);
        $this->actingAs($user)->get('/portal/hr/dtr/report?date=2026-12-10')->assertOk()->assertSee('[ ] Call &lt;script&gt;unsafe&lt;/script&gt;', false)->assertSee('[x] Prepared checklist')->assertDontSee('<script>unsafe</script>', false);
    }
}
