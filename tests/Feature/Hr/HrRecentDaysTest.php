<?php

namespace Tests\Feature\Hr;

use App\Models\DtrEntry;
use App\Models\DtrSetting;
use App\Models\HrEmployee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HrRecentDaysTest extends TestCase
{
    use RefreshDatabase;

    public function test_recent_history_is_personal_newest_first_and_remains_available_during_date_lookup(): void
    {
        config(['hr.enabled' => true]);
        $user = User::factory()->create(['role' => 'sales']);
        HrEmployee::create(['user_id' => $user->id, 'status' => 'active']);
        DtrSetting::create(['user_id' => $user->id, 'timezone' => 'Asia/Manila', 'is_complete' => true, 'schedule_type' => 'fixed', 'sched_in' => '08:00', 'sched_out' => '17:00', 'std_hours' => 8, 'break_hours' => 1, 'break_after' => 6, 'grace_mins' => 10]);
        DtrEntry::create(['user_id' => $user->id, 'work_date' => '2026-12-10', 'time_in' => '08:00', 'time_out' => '17:00', 'tasks' => [['task' => 'Own work', 'status' => 'done']]]);
        DtrEntry::create(['user_id' => $user->id, 'work_date' => '2026-12-11', 'time_in' => '08:15', 'time_out' => '17:00', 'tasks' => [['task' => 'Own open', 'status' => 'todo']]]);
        $other = User::factory()->create(['role' => 'sales']);
        DtrEntry::create(['user_id' => $other->id, 'work_date' => '2026-12-12', 'remarks' => 'Private other employee']);
        $this->actingAs($user)->get('/portal/hr/dtr?date=2026-12-10')->assertOk()->assertInertia(fn ($page) => $page->has('entries', 1)->has('recentEntries', 2)->where('recentEntries.0.work_date', '2026-12-11')->where('recentEntries.0.attendance', 'Late')->where('recentEntries.0.open_count', 1)->where('recentEntries.1.net_hrs', 8)->where('recentEntries.1.variance', 0)->where('recentEntries.1.attendance', 'On Time')->where('recentEntries.1.tasks_count', 1));
    }
}
