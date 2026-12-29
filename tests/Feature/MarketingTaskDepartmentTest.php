<?php

namespace Tests\Feature;

use App\Models\LeadTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class MarketingTaskDepartmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_and_reopen_a_marketing_task_in_all_tasks(): void
    {
        Mail::fake();
        Notification::fake();
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($admin)->from('/admin/tasks')->post('/api/tasks', [
            'task_type' => 'dept', 'title' => 'Synthetic campaign preparation',
            'category' => 'General', 'department' => 'marketing', 'due_at' => now()->addDay()->toDateTimeString(),
        ])->assertRedirect('/admin/tasks')->assertSessionHasNoErrors();
        $task = LeadTask::where('title', 'Synthetic campaign preparation')->sole();
        $this->assertSame('marketing', $task->department);
        $this->get('/admin/tasks')->assertOk()->assertInertia(fn ($page) => $page
            ->component('admin/Tasks')->has('all_tasks', 1)->where('all_tasks.0.department', 'marketing'));
    }

    public function test_admin_can_move_a_task_to_marketing_and_invalid_departments_stay_rejected(): void
    {
        Mail::fake();
        Notification::fake();
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $task = LeadTask::create(['title' => 'Synthetic campaign review', 'created_by' => $admin->id,
            'assignee_id' => $admin->id, 'department' => 'sales']);
        $this->actingAs($admin)->patchJson('/api/tasks/'.$task->id, ['department' => 'marketing'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('marketing', $task->fresh()->department);
        $this->patchJson('/api/tasks/'.$task->id, ['department' => 'unknown'])->assertUnprocessable()->assertJsonValidationErrors('department');
        $this->assertSame('marketing', $task->fresh()->department);
    }
}
