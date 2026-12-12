<?php

namespace Tests\Feature\Leads;

use App\Models\Lead;
use App\Models\LeadNote;
use App\Models\MessageLog;
use App\Models\Program;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EducationProfileNotesTest extends TestCase
{
    use RefreshDatabase;

    public static function educationRecords(): array
    {
        return [
            'pipeline lead' => [[]],
            'education student' => [['is_student' => true]],
            'English learner' => [['is_english_student' => true, 'english_stage' => 'Enrolled']],
            'legacy English learner' => [['is_english_student' => true, 'stage' => 'English Pro']],
            'student handed to immigration' => [['is_student' => true, 'is_immigration_case' => true]],
        ];
    }

    #[DataProvider('educationRecords')]
    public function test_education_can_post_and_reply_on_records_in_its_lists(array $attributes): void
    {
        $emma = User::factory()->create(['role' => 'education', 'module_permissions' => []]);
        $lead = Lead::create(array_merge(['first_name' => 'Test', 'last_name' => 'Education'], $attributes));
        $this->assertTrue(Lead::whereKey($lead->id)->where(fn ($query) => $query
            ->where(fn ($pipeline) => $pipeline->inLeadPipeline())
            ->orWhere(fn ($students) => $students->inStudentsRegister()))->exists());

        $this->actingAs($emma)->post("/admin/leads/{$lead->id}/notes", ['body' => 'Education follow-up'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $root = $lead->notes()->firstOrFail();
        $this->assertSame($emma->id, $root->user_id);

        $this->post("/portal/education/leads/{$lead->id}/notes", ['body' => 'Follow-up reply', 'parent_id' => $root->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('lead_notes', ['lead_id' => $lead->id, 'parent_id' => $root->id, 'user_id' => $emma->id, 'body' => 'Follow-up reply']);
        $this->getJson("/admin/leads/{$lead->id}/notes")->assertOk()->assertJsonCount(2, 'notes');
        $this->post("/admin/leads/{$lead->id}/notes/{$root->id}", ['body' => 'Updated follow-up'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Updated follow-up', $root->fresh()->body);
    }

    public function test_education_cannot_read_post_or_reply_on_unrelated_department_records(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'education']));
        foreach (['is_immigration_case', 'is_accommodation_client'] as $flag) {
            $lead = Lead::create(['first_name' => 'Other', 'last_name' => 'Department', $flag => true]);
            $parent = LeadNote::create(['lead_id' => $lead->id, 'body' => 'Private department note']);
            $this->getJson("/admin/leads/{$lead->id}/notes")->assertForbidden();
            foreach ([null, $parent->id] as $parentId) {
                $this->post("/admin/leads/{$lead->id}/notes", ['body' => 'Blocked', 'parent_id' => $parentId])->assertForbidden();
            }
            $this->assertSame(1, $lead->notes()->count());
        }
    }

    public function test_education_cannot_reply_to_a_note_from_a_different_profile(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'education']));
        $lead = Lead::create(['first_name' => 'Test', 'last_name' => 'One']);
        $other = Lead::create(['first_name' => 'Test', 'last_name' => 'Two']);
        $parent = LeadNote::create(['lead_id' => $other->id, 'body' => 'Different profile']);
        $this->post("/admin/leads/{$lead->id}/notes", ['body' => 'Wrong parent', 'parent_id' => $parent->id])
            ->assertSessionHasErrors('parent_id');
        $this->assertFalse($lead->notes()->exists());
    }

    public function test_student_last_contact_uses_contact_events_and_auckland_dates(): void
    {
        $this->withoutVite();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-10-03 11:30:00', 'UTC'));
        $this->actingAs(User::factory()->create(['role' => 'education']));
        $lead = Lead::create(['first_name' => 'Test', 'last_name' => 'Student', 'is_student' => true]);
        $path = "/portal/education/leads/{$lead->id}";
        $overview = fn () => $this->get($path.'?nav=students')->assertOk()->inertiaProps()['overview'];

        $log = [
            'recipient_id' => $lead->id, 'recipient_address' => 'test@example.test',
            'channel' => 'email', 'body' => 'Test message',
        ];
        foreach (['queued', 'failed', 'bounced'] as $status) {
            MessageLog::create($log + ['recipient_type' => 'lead', 'status' => $status]);
        }
        $lead->notes()->create(['kind' => 'general', 'body' => 'Internal progress update']);
        $this->assertNull($overview()['student_last_contact']);

        MessageLog::create($log + [
            'recipient_type' => Lead::class, 'status' => 'sent', 'sent_at' => '2026-09-19 06:00:00',
        ]);
        MessageLog::create($log + [
            'recipient_type' => 'lead', 'status' => 'sent', 'sent_at' => '2026-09-26 11:00:00',
        ]);
        $this->assertSame([
            'at' => '2026-09-26T23:00:00+12:00', 'days' => 8,
        ], $overview()['student_last_contact']);

        \App\Models\EmailReply::create([
            'lead_id' => $lead->id, 'direction' => 'inbound', 'from_email' => 'test@example.test',
            'to_email' => 'staff@example.test', 'received_at' => '2026-10-03 10:00:00',
        ]);
        $this->assertSame([
            'at' => '2026-10-03T23:00:00+13:00', 'days' => 1,
        ], $overview()['student_last_contact']);

        $lead->notes()->create(['kind' => 'client_contact', 'body' => 'Logged a call']);
        $this->assertSame([
            'at' => '2026-10-04T00:30:00+13:00', 'days' => 0,
        ], $overview()['student_last_contact']);

        $direct = $this->get($path)->assertOk()->inertiaProps();
        $this->assertTrue($direct['isEducationStudentProfile']);
        $this->assertSame($overview()['student_last_contact'], $direct['overview']['student_last_contact']);

        $leadRecord = Lead::create(['first_name' => 'Pipeline', 'last_name' => 'Lead']);
        $shared = $this->get("/portal/education/leads/{$leadRecord->id}")->assertOk()->inertiaProps();
        $this->assertFalse($shared['isEducationStudentProfile']);
        $this->assertArrayNotHasKey('student_last_contact', $shared['overview']);
    }

    public function test_student_last_contact_reads_contact_actions_from_the_activity_log(): void
    {
        $this->withoutVite();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-10-03 11:30:00', 'UTC'));
        $this->actingAs(User::factory()->create(['role' => 'education']));
        $student = Lead::create(['first_name' => 'Synthetic', 'last_name' => 'Student', 'is_student' => true]);
        $other = Lead::create(['first_name' => 'Other', 'last_name' => 'Lead']);
        $path = "/portal/education/leads/{$student->id}";
        $writeLog = function (Lead $lead, array $changes, string $at): void {
            $log = new \App\Models\ActivityLog([
                'action' => 'lead.updated',
                'properties' => ['subject_type' => 'Lead', 'subject_id' => $lead->id, 'changes' => $changes],
            ]);
            $log->created_at = $at;
            $log->save();
        };

        $writeLog($student, ['status' => ['old' => 'New Leads', 'new' => 'Contact Attempted']], '2026-10-02 01:00:00');
        $writeLog($student, ['phone' => ['old' => null, 'new' => '5550100']], '2026-10-03 10:30:00');
        $writeLog($student, ['status' => ['old' => 'Contact Attempted', 'new' => 'Contacted for Booking']], '2026-10-05 10:00:00');
        $writeLog($other, ['status' => ['old' => 'New Leads', 'new' => 'Contacted for Booking']], '2026-10-03 10:00:00');

        $props = $this->get($path.'?tab=personal')->assertOk()->inertiaProps();
        $this->assertTrue($props['isEducationStudentProfile']);
        $this->assertSame([
            'at' => '2026-10-02T14:00:00+13:00', 'days' => 2, 'activity' => 'Contact Attempted',
        ], $props['overview']['student_last_contact']);

        $writeLog($student, ['status' => ['old' => 'Contact Attempted', 'new' => 'Contacted for Booking']], '2026-10-03 10:45:00');
        $this->assertSame([
            'at' => '2026-10-03T23:45:00+13:00', 'days' => 1, 'activity' => 'Contacted for Booking',
        ], $this->get($path.'?nav=students')->assertOk()->inertiaProps()['overview']['student_last_contact']);

        $student->notes()->create(['kind' => 'client_contact', 'body' => 'Recorded a later call.']);
        $this->assertSame([
            'at' => '2026-10-04T00:30:00+13:00', 'days' => 0,
        ], $this->get($path)->assertOk()->inertiaProps()['overview']['student_last_contact']);
    }

    public function test_shared_recent_activity_loads_existing_notes_across_staff_portals(): void
    {
        $this->withoutVite();
        $emma = User::factory()->create(['role' => 'education', 'name' => 'Synthetic Emma']);
        $agent = User::factory()->create(['role' => 'agent']);
        $lead = Lead::create(['first_name' => 'Test', 'last_name' => 'Shared lead', 'agent_id' => $agent->id]);
        $program = Program::create(['title' => 'Synthetic programme', 'level' => 7, 'category' => 'bachelors', 'status' => 'published']);
        $legacy = LeadNote::create(['lead_id' => $lead->id, 'user_id' => $emma->id, 'body' => 'Legacy note']);
        $body = "Contact made.\nFull follow-up details appear here.";
        $this->actingAs($emma)->post("/portal/education/leads/{$lead->id}/notes", [
            'body' => $body, 'programs' => [$program->title], 'kind' => 'pre_screen',
            'pre_screen_mode' => 'call', 'education_report_activity' => 'follow_up', 'parent_id' => $legacy->id,
        ])->assertSessionHasNoErrors();
        $followUp = $lead->notes()->create([
            'user_id' => $emma->id, 'kind' => 'client_contact', 'body' => 'Phone follow-up',
            'follow_up_channel' => 'phone',
        ]);
        MessageLog::create(['recipient_type' => 'lead', 'recipient_id' => $lead->id, 'channel' => 'email',
            'recipient_address' => 'synthetic@example.test', 'subject' => 'Email about next steps', 'body' => 'Private message body',
            'status' => 'sent', 'triggered_by_user_id' => $emma->id]);

        $states = [
            [$emma, "/portal/education/leads/{$lead->id}"],
            [User::factory()->create(['role' => 'immigration_manager']), "/portal/immigration/leads/{$lead->id}"],
            [User::factory()->create(['role' => 'admin']), "/admin/leads/{$lead->id}"],
        ];
        foreach ($states as [$viewer, $path]) {
            $props = $this->actingAs($viewer)->get($path)->assertOk()->inertiaProps();
            $this->assertTrue($props['showRecentActivity']);
            $this->assertCount(3, $props['notes']);
            $note = collect($props['notes'])->firstWhere('body', $body);
            $this->assertSame('Synthetic Emma', $note['author_name']);
            $this->assertSame('education', $note['author_role']);
            $this->assertSame('pre_screen', $note['kind']);
            $this->assertSame('call', $note['pre_screen_mode']);
            $this->assertSame('phone', collect($props['notes'])->firstWhere('id', $followUp->id)['follow_up_channel']);
            $this->assertSame([$program->title], $note['programs']);
            $this->assertEquals($legacy->id, $note['parent_id']);
            $this->assertNotEmpty($note['created_at']);
            $this->assertSame('Synthetic Emma', collect($props['notes'])->firstWhere('id', $legacy->id)['author_name']);
            $this->assertSame('Email about next steps', $props['recentCommunications'][0]['title']);
            $this->assertArrayNotHasKey('body', $props['recentCommunications'][0]);
        }

        $external = $this->actingAs($agent)->get("/portal/agent/leads/{$lead->id}")->assertOk()->inertiaProps();
        $this->assertFalse($external['showRecentActivity']);
        $this->assertSame([], $external['recentCommunications']);
        $this->actingAs(User::factory()->create(['role' => 'lead', 'lead_id' => $lead->id]))
            ->get("/admin/leads/{$lead->id}")->assertForbidden();
    }
}
