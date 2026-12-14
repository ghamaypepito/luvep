<?php

namespace Tests\Feature\Hr;

use App\Models\DtrSetting;
use App\Models\HrEmployee;
use App\Models\User;
use App\Services\Hr\WorkingCalendar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HrPhilippineHolidaysTest extends TestCase
{
    use RefreshDatabase;

    public function test_proclaimed_holidays_are_shown_and_special_working_day_remains_working(): void
    {
        config(['hr.enabled' => true]);
        $user = User::factory()->create(['role' => 'sales']);
        $employee = HrEmployee::create(['user_id' => $user->id, 'status' => 'active']);
        DtrSetting::create(['user_id' => $user->id, 'timezone' => 'Asia/Manila', 'team' => 'Philippines', 'schedule_type' => 'fixed', 'sched_in' => '08:00', 'sched_out' => '17:00', 'is_complete' => true]);
        $this->actingAs($user)->get('/portal/hr/calendar?date=2027-02-25&view=day')->assertOk()->assertInertia(fn ($page) => $page->where('events', fn ($events) => collect($events)->contains(fn ($event) => str_contains($event['title'], 'EDSA'))));
        $this->assertTrue(app(WorkingCalendar::class)->day($employee, '2027-02-25')['working']);
        $this->assertSame('Good Friday', config('dtr_holidays.PH.2027-03-26'));
        $this->assertSame('Eid’l Fitr', config('dtr_holidays.PH.2026-03-20'));
        $this->assertFalse(app(WorkingCalendar::class)->day($employee, '2027-03-26')['working']);
    }
}
