<?php

namespace Tests\Feature;

use App\Models\PersonalCalendarTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PersonalTaskCalendarTest extends TestCase
{
    use RefreshDatabase;

    public function test_tasks_are_private_and_an_unfinished_task_carries_forward_without_changing_its_date(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-01 08:00', 'Pacific/Auckland'));
        $owner = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $other = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN, 'is_active' => true]);
        $url = '/admin/my-task-calendar';

        $this->actingAs($owner)->post($url, ['title' => 'Review report', 'due_on' => '2026-12-31', 'user_id' => $other->id])
            ->assertSessionHasNoErrors()->assertRedirect($url.'?day=2026-12-31');
        $task = PersonalCalendarTask::sole();
        $this->assertEquals($owner->id, $task->user_id);
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->component('admin/PersonalCalendar')->where('today', '2027-01-01')
            ->has('tasks', 0)->has('agenda', 1)->where('agenda.0.due_on', '2026-12-31'));

        $this->actingAs($other)->get($url)->assertInertia(fn (Assert $page) => $page
            ->component('admin/PersonalCalendar')->has('tasks', 0)->has('agenda', 0));
        $this->patch($url.'/'.$task->id, ['completed' => true])->assertNotFound();

        $this->actingAs($owner)->from($url)->patch($url.'/'.$task->id, ['completed' => true])->assertRedirect($url);
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->component('admin/PersonalCalendar')->has('agenda', 0));
        $this->patch($url.'/'.$task->id, ['title' => 'Review again', 'due_on' => '2027-01-03', 'completed' => false])
            ->assertRedirect($url.'?day=2027-01-03');
        $this->assertDatabaseHas('personal_calendar_tasks', ['id' => $task->id, 'title' => 'Review again', 'due_on' => '2027-01-03', 'completed_at' => null]);
    }

    public function test_reminders_follow_new_zealand_dates_and_are_deduplicated_on_retry(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-01 08:00', 'Pacific/Auckland'));
        $owner = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $other = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        foreach (['2026-12-30', '2026-12-31', '2027-01-01', '2027-01-02'] as $date) {
            PersonalCalendarTask::create(['user_id' => $owner->id, 'title' => 'Review report', 'due_on' => $date]);
        }
        PersonalCalendarTask::create(['user_id' => $other->id, 'title' => 'Finished', 'due_on' => '2027-01-01', 'completed_at' => now()]);

        $this->artisan('personal-calendar:remind')->assertSuccessful();
        $this->artisan('personal-calendar:remind')->assertSuccessful();

        $notifications = $owner->notifications()->get()->keyBy('type');
        $this->assertCount(3, $notifications);
        $this->assertSame('1 due today · 2 overdue.', $notifications['personal_calendar.today']->data['body']);
        $this->assertSame('/admin/my-task-calendar?day=2027-01-02', $notifications['personal_calendar.upcoming']->data['link']);
        $this->assertSame('1 unfinished from yesterday.', $notifications['personal_calendar.overdue']->data['body']);
        $this->assertFalse($other->notifications()->exists());
    }
}
