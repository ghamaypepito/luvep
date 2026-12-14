<?php

namespace Tests\Feature\Hr;

use App\Models\DtrEntry;
use App\Models\DtrSetting;
use App\Models\HrAuditEvent;
use App\Models\HrEmployee;
use App\Models\HrShift;
use App\Models\User;
use App\Services\Hr\ClockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class HrLegacyTransitionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fixture(): array
    {
        config(['hr.enabled' => true]);
        Carbon::setTestNow(Carbon::parse('2026-12-14 01:30:00', 'UTC'));
        $user = User::factory()->create(['role' => 'immigration_manager']);
        $setting = DtrSetting::create(['user_id' => $user->id, 'timezone' => 'Asia/Manila', 'team' => 'Philippines', 'sched_in' => '08:00', 'sched_out' => '17:00', 'is_complete' => true, 'schedule_type' => 'fixed']);
        $employee = HrEmployee::create(['user_id' => $user->id, 'status' => 'active']);
        $entry = DtrEntry::create(['user_id' => $user->id, 'work_date' => '2026-12-14', 'time_in' => '05:08', 'remarks' => 'Original notes', 'tasks' => [['task' => 'Existing work', 'status' => 'todo']]]);
        $entry->forceFill(['hr_status' => 'legacy', 'time_source' => 'manual'])->save();

        return [$employee, $entry];
    }

    public function test_connection_preserves_original_clock_and_evidence_without_a_second_clock_in(): void
    {
        [$employee,$entry] = $this->fixture();
        $clock = app(ClockService::class);
        $shift = $clock->connectLegacyClock($employee);
        $this->assertSame('2026-12-13 21:08:00', $shift->started_at->utc()->format('Y-m-d H:i:s'));
        $state = $clock->state($employee);
        $this->assertSame('working', $state['status']);
        $this->assertSame(15720, $state['working_seconds']);
        $this->assertSame(0, $state['break_seconds']);
        $this->assertFalse($state['can_clock_in']);
        $this->assertSame('live', $entry->fresh()->time_source);
        $this->assertSame('Original notes', $entry->fresh()->remarks);
        $this->assertSame('Existing work', $entry->fresh()->tasks[0]['task']);
        $this->assertNull($clock->connectLegacyClock($employee));
        $this->assertDatabaseCount('hr_shifts', 1);
        $this->assertDatabaseCount('dtr_entries', 1);
        $this->assertSame(1, HrAuditEvent::where('action', 'clock.legacy_connected')->count());
        $this->assertSame(1, \App\Models\HrDtrRevision::where('action', 'dtr.legacy_clock_connected')->count());
        $this->assertNull(\App\Models\HrDtrRevision::where('action', 'dtr.legacy_clock_connected')->value('actor_id'));
    }

    public function test_inactive_closed_stale_and_ambiguous_records_are_not_connected(): void
    {
        [$employee,$entry] = $this->fixture();
        $clock = app(ClockService::class);
        $employee->update(['status' => 'candidate']);
        $this->assertNull($clock->connectLegacyClock($employee));
        $employee->update(['status' => 'active']);
        $entry->update(['time_out' => '09:00']);
        $this->assertNull($clock->connectLegacyClock($employee));
        $entry->update(['time_out' => null]);
        $entry->forceFill(['work_date' => '2026-12-01'])->save();
        $this->assertNull($clock->connectLegacyClock($employee));
        $entry->forceFill(['work_date' => '2026-12-14'])->save();
        DtrEntry::create(['user_id' => $employee->user_id, 'work_date' => '2026-12-13', 'time_in' => '23:00']);
        $this->assertNull($clock->connectLegacyClock($employee));
        $this->assertDatabaseCount('hr_shifts', 0);
    }

    public function test_existing_live_shift_or_reviewed_report_is_never_overwritten(): void
    {
        [$employee,$entry] = $this->fixture();
        $entry->forceFill(['hr_status' => 'reviewed'])->save();
        $this->assertNull(app(ClockService::class)->connectLegacyClock($employee));
        $entry->forceFill(['hr_status' => 'legacy'])->save();
        HrShift::create(['hr_employee_id' => $employee->id, 'work_date' => '2026-12-14', 'timezone' => 'Asia/Manila', 'started_at' => '2026-12-14 00:00:00', 'active_guard' => 1]);
        $this->assertNull(app(ClockService::class)->connectLegacyClock($employee));
        $this->assertSame('manual', $entry->fresh()->time_source);
    }

    public function test_command_is_dry_by_default_and_apply_is_repeat_safe(): void
    {
        [$employee,$entry] = $this->fixture();
        $this->artisan('hr:connect-legacy-clocks')->assertExitCode(0);
        $this->assertDatabaseCount('hr_shifts', 0);
        $this->artisan('hr:connect-legacy-clocks', ['--apply' => true])->assertExitCode(0);
        $this->artisan('hr:connect-legacy-clocks', ['--apply' => true])->assertExitCode(0);
        $this->assertDatabaseCount('hr_shifts', 1);
    }

    public function test_activation_connects_recorded_clock_and_subsequent_clock_actions_keep_original_start(): void
    {
        [$employee,$entry] = $this->fixture();
        $employee->update(['status' => 'candidate']);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->patchJson('https://hr.luvep.com/people/'.$employee->id, ['version' => 0, 'status' => 'active', 'manager_user_id' => $admin->id, 'reviewer_user_id' => $admin->id])->assertOk();
        $clock = app(ClockService::class);
        $shift = HrShift::first();
        $this->assertSame('05:08', $shift->started_at->setTimezone('Asia/Manila')->format('H:i'));
        $clock->transition($employee, 'break_out', (string) \Illuminate\Support\Str::uuid(), $employee->fresh()->clock_version);
        Carbon::setTestNow(Carbon::parse('2026-12-14 01:40:00', 'UTC'));
        $clock->transition($employee, 'break_in', (string) \Illuminate\Support\Str::uuid(), $employee->fresh()->clock_version);
        Carbon::setTestNow(Carbon::parse('2026-12-14 02:00:00', 'UTC'));
        $clock->transition($employee, 'clock_out', (string) \Illuminate\Support\Str::uuid(), $employee->fresh()->clock_version);
        $state = $clock->state($employee);
        $this->assertSame(600, $state['break_seconds']);
        $this->assertSame(16920, $state['working_seconds']);
        $this->assertSame('10:00', $entry->fresh()->time_out);
    }

    public function test_connecting_an_empty_legacy_day_carries_open_work_once_without_changing_yesterday(): void
    {
        [$employee,$entry] = $this->fixture();
        $entry->update(['tasks' => []]);
        $previous = DtrEntry::create(['user_id' => $employee->user_id, 'work_date' => '2026-12-11', 'tasks' => [['task' => 'Unfinished follow-up', 'status' => 'todo']]]);
        app(ClockService::class)->connectLegacyClock($employee);
        $this->assertSame('Unfinished follow-up', $entry->fresh()->tasks[0]['task']);
        $this->assertSame('2026-12-11', $entry->fresh()->tasks[0]['origin_date']);
        app(ClockService::class)->connectLegacyClock($employee);
        $this->assertCount(1, $entry->fresh()->tasks);
        $this->assertSame('todo', $previous->fresh()->tasks[0]['status']);
    }

    public function test_connecting_legacy_clock_carries_notes_even_when_today_already_has_tasks(): void
    {
        [$employee, $entry] = $this->fixture();
        $entry->update(['remarks' => null]);
        $previous = DtrEntry::create(['user_id' => $employee->user_id, 'work_date' => '2026-12-11', 'remarks' => 'Continue these notes']);
        app(ClockService::class)->connectLegacyClock($employee);
        $this->assertSame('Continue these notes', $entry->fresh()->remarks);
        $this->assertSame('Existing work', $entry->fresh()->tasks[0]['task']);
        $this->assertSame('Continue these notes', $previous->fresh()->remarks);
    }
}
