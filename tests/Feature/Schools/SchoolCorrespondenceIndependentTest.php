<?php

namespace Tests\Feature\Schools;

use App\Mail\TemplatedMessage;
use App\Models\ActivityLog;
use App\Models\MessageLog;
use App\Models\School;
use App\Models\SchoolWorkspaceRecord;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SchoolCorrespondenceIndependentTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private User $staff;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        Mail::fake();
        $this->staff = User::factory()->create(['role' => 'education']);
        $this->actingAs($this->staff);
        $this->school = School::create(['name' => 'Synthetic Independent School', 'contacts' => [['name' => 'Office', 'email' => 'office@example.test']]]);
        $this->url = '/portal/education/schools/'.$this->school->id.'/management-email';
    }

    private function payload(): array
    {
        return ['to' => 'OFFICE@example.test', 'cc' => ['OFFICE@example.test', 'COPY@example.test', 'copy@example.test'], 'subject' => 'Synthetic only', 'body' => '<p>Synthetic text</p>'];
    }

    public function test_audit_failure_rolls_back_files_message_and_record_without_queue(): void
    {
        ActivityLog::creating(function ($log) {
            if ($log->action === 'school.workspace_saved') {
                throw new \RuntimeException('Synthetic rollback');
            }
        });
        $this->post($this->url, $this->payload() + ['attachments' => [UploadedFile::fake()->create('synthetic.pdf', 2, 'application/pdf')]])->assertStatus(500);
        $this->assertDatabaseCount('message_logs', 0);
        $this->assertDatabaseCount('school_workspace_records', 0);
        $this->assertDatabaseCount('school_workspace_files', 0);
        $this->assertSame([], Storage::disk('local')->allFiles('school-workspace'));
        Mail::assertNothingOutgoing();
    }

    public function test_partial_upload_failure_cleans_new_files_before_any_queue(): void
    {
        $manager = app('filesystem');
        $path = 'school-workspace/'.$this->school->id.'/first.pdf';
        $disk = \Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->twice()->andReturn($path, false);
        $disk->shouldReceive('delete')->once()->with([$path])->andReturnTrue();
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        try {
            $this->postJson($this->url, $this->payload() + ['attachments' => [UploadedFile::fake()->create('first.pdf', 2, 'application/pdf'), UploadedFile::fake()->create('second.pdf', 2, 'application/pdf')]])->assertUnprocessable()->assertJsonValidationErrors('attachments');
            $this->assertDatabaseCount('message_logs', 0);
            $this->assertDatabaseCount('school_workspace_records', 0);
            Mail::assertNothingOutgoing();
        } finally {
            Storage::swap($manager);
        }
    }

    public function test_send_retains_linked_metadata_when_followup_is_edited_and_stale_edit_denied(): void
    {
        $this->post($this->url, $this->payload())->assertSessionHasNoErrors();
        Mail::assertQueued(TemplatedMessage::class, fn ($m) => array_column($m->envelope()->cc, 'address') === ['copy@example.test']);
        $record = SchoolWorkspaceRecord::sole();
        $before = $record->data;
        $log = MessageLog::sole();
        $edit = ['version' => 1, 'status' => 'Completed', 'communicated_on' => $before['communicated_on'], 'subject' => 'Updated follow-up', 'type' => 'Email', 'contact' => $before['contact'], 'staff_id' => $this->staff->id, 'summary' => 'Synthetic follow-up'];
        $route = '/portal/education/schools/'.$this->school->id.'/management/communication/'.$record->id;
        $this->post($route, $edit)->assertSessionHasNoErrors();
        $after = $record->fresh()->data;
        foreach (['message_log_id', 'to', 'cc'] as $key) {
            $this->assertSame($before[$key], $after[$key]);
        }$this->postJson($route, $edit)->assertUnprocessable()->assertJsonValidationErrors('record');
        $this->assertSame('Updated follow-up', $record->fresh()->data['subject']);
        $this->assertSame($log->subject, MessageLog::sole()->subject);
        Mail::assertQueued(TemplatedMessage::class, 1);
    }

    public function test_email_boundary_denies_extra_grants_inactive_and_preview_sessions(): void
    {
        foreach ([['role' => 'agent', 'portal_access' => ['education']], ['role' => 'education', 'is_active' => false], ['role' => 'finance', 'portal_access' => ['education']]] as $attrs) {
            $this->actingAs(User::factory()->create($attrs))->postJson($this->url, $this->payload())->assertForbidden();
        }
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin)->postJson('/admin/user-view/'.$this->staff->id)->assertOk();
        $this->withHeader('X-Luvep-User-View', session('user_view.token'))->postJson($this->url, $this->payload())->assertForbidden();
        Mail::assertNothingOutgoing();
        $this->assertDatabaseCount('message_logs', 0);
    }

    public function test_stale_contact_and_malformed_message_are_rejected_without_queue(): void
    {
        $this->school->update(['contacts' => [['name' => 'Current', 'email' => 'changed@example.test']]]);
        $this->postJson($this->url, $this->payload())->assertUnprocessable()->assertJsonValidationErrors('to');
        $payload = $this->payload();
        $payload['to'] = 'changed@example.test';
        $payload['subject'] = "bad\r\nheader";
        $this->postJson($this->url, $payload)->assertUnprocessable()->assertJsonValidationErrors('subject');
        $payload['subject'] = 'valid';
        $payload['body'] = '<p><br></p>';
        $this->postJson($this->url, $payload)->assertUnprocessable()->assertJsonValidationErrors('body');
        Mail::assertNothingOutgoing();
        $this->assertDatabaseCount('message_logs',0);
    }
}
