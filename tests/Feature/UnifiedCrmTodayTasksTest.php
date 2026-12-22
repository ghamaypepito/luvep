<?php

namespace Tests\Feature;

use App\Models\LeadTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UnifiedCrmTodayTasksTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_assigned_open_unsnoozed_tasks_in_the_staff_day_can_be_seen_and_completed(): void
    {
        $this->app['env'] = 'local';
        $this->travelTo(now('UTC')->setDate(2026, 12, 21)->setTime(17, 0));
        $this->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        [$me, $other] = User::factory()->count(2)->create(['role' => 'admin', 'is_active' => true]);
        $make = fn ($attrs) => LeadTask::create($attrs + [
            'title' => 'Review proposal', 'due_at' => '2026-12-21 18:00:00', 'assignee_id' => $me->id,
        ]);
        $mine = $make([]);
        $shared = $make(['assignee_id' => $other->id, 'additional_assignee_ids' => [(string) $me->id], 'due_at' => '2026-12-21 16:00:00']);
        $hidden = [
            $make(['assignee_id' => $other->id, 'created_by' => $me->id]),
            $make(['completed' => true]), $make(['snoozed_until' => now()->addHour()]),
            $make(['due_at' => '2026-12-21 15:59:59']), $make(['due_at' => '2026-12-22 16:00:00']),
            $make(['due_at' => null]),
        ];
        $url = '/portal/unified-crm/tasks/';
        $today = $url.'today?timezone=Asia%2FManila';
        $complete = fn ($task) => $this->postJson($url.$task->id.'/complete', ['timezone' => 'Asia/Manila']);
        $this->actingAs($me)->getJson($today)->assertOk()->assertJsonCount(2, 'tasks')
            ->assertJsonPath('tasks.0.id', $shared->id)->assertJsonPath('tasks.0.shared', true)
            ->assertJsonPath('tasks.1.id', $mine->id);
        foreach ($hidden as $task) {
            $complete($task)->assertNotFound();
        }
        $this->actingAs($other);
        $complete($mine)->assertNotFound();
        $this->actingAs($me);
        $complete($shared)->assertOk();
        $this->assertDatabaseHas('lead_tasks', ['id' => $shared->id, 'completed' => true, 'status' => 'completed', 'completed_by' => $me->id]);
        $this->getJson($today)->assertJsonCount(1, 'tasks')->assertJsonPath('tasks.0.id', $mine->id);
        $this->actingAs($other)->getJson($today)->assertJsonCount(1, 'tasks')->assertJsonPath('tasks.0.id', $hidden[0]->id);
    }
}
