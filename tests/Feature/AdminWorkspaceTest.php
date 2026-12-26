<?php

namespace Tests\Feature;

use App\Models\LeadTask;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminWorkspaceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        app('db')->purge('sqlite');
        Schema::create('users', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('role');
            $t->boolean('is_active');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('creative_requests', function ($t) {
            $t->id();
            $t->integer('lead_task_id');
            $t->softDeletes();
        });
        Schema::create('lead_tasks', function ($t) {
            $t->id();
            $t->string('title');
            $t->string('status')->default('not_started');
            $t->boolean('completed')->default(false);
            foreach (['assignee_id', 'created_by', 'completed_by', 'lead_id'] as $f) {
                $t->integer($f)->nullable();
            }
            foreach (['description', 'priority', 'department', 'category', 'type', 'additional_assignee_ids', 'due_at', 'completed_at'] as $f) {
                $t->text($f)->nullable();
            }
            $t->timestamps();
            $t->softDeletes();
        });
        (require database_path('migrations/2026_12_18_120000_create_admin_task_workspace.php'))->up();
    }

    public function test_shared_task_round_trip(): void
    {
        $u = User::withoutEvents(fn () => User::forceCreate(['name' => 'Test', 'role' => 'admin', 'is_active' => true]));
        $this->actingAs($u);
        $task = LeadTask::withoutEvents(fn () => LeadTask::create(['title' => 'Test', 'priority' => 'high', 'due_at' => '2026-12-23 17:00:00']));
        $path = '/admin/tasks/workspace';
        $res = $this->getJson($path)->assertOk();
        $row = $res->json('records.2');
        $row['fields'] = ['status'];
        $row['status'] = 'done';
        $payload = ['revision' => 0, 'changes' => [$row]];
        $this->postJson($path, $payload)->assertOk();
        $this->assertTrue($task->refresh()->completed);
        $this->assertSame('17:00', $task->due_at->format('H:i'));
        $this->postJson($path, $payload)->assertConflict();
        $task->update(['title' => 'Classic edit']);
        $this->getJson($path)->assertJsonPath('records.2.name', 'Classic edit');
        $this->postJson('/admin/tasks/layout', ['layout' => 'workspace'])->assertNoContent();
        $this->postJson($path, ['revision' => 1, 'changes' => [
            ['type' => 'task', 'name' => 'New', 'id' => fake()->uuid(), 'parent' => 'inbox', 'priority' => 'High', 'status' => 'todo'],
        ]])->assertOk();
        $this->assertDatabaseHas('lead_tasks', ['title' => 'New', 'priority' => 'high']);
        $this->postJson($path, ['revision' => 2, 'changes' => [], 'order' => ['task-1', 'luvep', 'inbox']])->assertOk();
        $this->postJson($path, array_replace($payload, ['revision' => 3]))->assertConflict();
        $u->role = 'sales';
        $this->getJson($path)->assertForbidden();
    }
}
