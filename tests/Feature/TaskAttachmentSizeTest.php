<?php

namespace Tests\Feature;

use App\Models\LeadTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TaskAttachmentSizeTest extends TestCase
{
    use RefreshDatabase;

    public static function uploadLimits(): array
    {
        return [
            '10 MB' => [10240, true],
            '15 MB' => [15360, true],
            '20 MB' => [20480, true],
            'over 20 MB' => [20481, false],
        ];
    }

    #[DataProvider('uploadLimits')]
    public function test_task_creation_and_editing_use_the_same_per_file_limit(int $kilobytes, bool $accepted): void
    {
        Mail::fake();
        Notification::fake();
        Storage::fake('public');
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($admin)->from('/admin/tasks');
        $existing = LeadTask::create([
            'title' => 'Existing task', 'created_by' => $admin->id, 'assignee_id' => $admin->id, 'department' => 'admin',
        ]);
        $file = fn () => UploadedFile::fake()->create('attachment.pdf', $kilobytes, 'application/pdf');

        $create = $this->post('/api/tasks', [
            'task_type' => 'dept', 'title' => 'New task', 'category' => 'General', 'department' => 'admin',
            'due_at' => now()->addDay()->toDateTimeString(), 'attachments' => [$file()],
        ]);
        if ($accepted) {
            $create->assertRedirect('/admin/tasks')->assertSessionHasNoErrors();
            $created = LeadTask::where('title', 'New task')->sole();
            Storage::disk('public')->assertExists($created->attachments()->sole()->file_path);
        } else {
            $create->assertSessionHasErrors('attachments.0');
            $this->assertDatabaseMissing('lead_tasks', ['title' => 'New task']);
        }

        $attach = $this->post('/api/tasks/'.$existing->id.'/attachments', ['attachments' => [$file()]]);
        if ($accepted) {
            $attach->assertRedirect('/admin/tasks')->assertSessionHasNoErrors();
            Storage::disk('public')->assertExists($existing->attachments()->sole()->file_path);
        } else {
            $attach->assertSessionHasErrors('attachments.0');
            $this->assertSame(0, $existing->attachments()->count());
        }
    }
}
