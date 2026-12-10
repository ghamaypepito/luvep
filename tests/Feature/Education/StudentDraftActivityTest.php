<?php

namespace Tests\Feature\Education;

use App\Models\ActivityLog;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class StudentDraftActivityTest extends TestCase
{
    use RefreshDatabase;

    public function test_education_overview_shows_the_latest_routine_student_draft_save_without_hiding_other_activity(): void
    {
        $this->withoutVite();
        Mail::fake();
        $staff = User::factory()->create(['role' => 'education']);
        $admin = User::factory()->create(['role' => 'admin']);
        $lead = Lead::create([
            'first_name' => 'Draft', 'last_name' => 'Example', 'email' => 'draft-activity@example.test',
            'status' => 'New Leads', 'is_student' => true, 'education_stage' => 'School Enrolment',
        ]);

        $payload = ['first_name' => 'Draft', 'family_name' => 'Example', 'email' => $lead->email];
        $this->travelTo(Carbon::parse('2026-11-18T10:54:30Z'));
        $this->postJson('/visa-interest/student/draft', $payload + ['phone' => '+64 21 555 0100'])
            ->assertOk()->assertJsonPath('draft_saved', true);

        foreach (['10:57:04', '10:57:41', '10:58:09', '10:58:09'] as $time) {
            $this->travelTo(Carbon::parse("2026-11-18T{$time}Z"));
            $this->postJson('/visa-interest/student/draft', $payload + ['school_name' => 'Example school'])
                ->assertOk()->assertJsonPath('draft_saved', true);
        }

        app(\App\Services\LeadIntakeService::class)->ingest('quick-lead:hero', $payload);
        app(\App\Services\LeadIntakeService::class)->ingest('quick-lead:hero', $payload);
        $this->actingAs($staff)->post("/admin/leads/{$lead->id}/notes", ['body' => 'A genuine internal note'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $lead->update(['education_stage' => 'Started Course']);

        $overview = $this->get("/portal/education/leads/{$lead->id}?nav=students")->assertOk()->inertiaProps();
        $activity = collect($overview['activity']);
        $routine = $activity->where('title', 'Student visa draft saved')->sole();
        $this->assertSame('source.resubmit', $routine['kind']);
        $this->assertSame('2026-11-18T10:58:09+00:00', $routine['date']);
        $this->assertSame(1, $activity->where('title', 'student-interest')->where('detail', 'Backfilled: phone')->count());
        $this->assertSame(2, $activity->where('title', 'quick-lead:hero')->count());
        $this->assertTrue($activity->contains(fn ($item) => isset($item['changes']['education_stage'])));
        $this->assertSame(['A genuine internal note'], array_column($overview['notes'], 'body'));

        $audit = ActivityLog::where('action', 'lead.resubmitted')
            ->where('properties->subject_id', $lead->id)->where('properties->form_type', 'student-interest');
        $this->assertSame(5, $audit->count());
        $this->assertSame('Example school', $lead->fresh()->ai_analysis['school_name']);
        $this->assertSame('Started Course', $lead->fresh()->education_stage);

        $adminActivity = collect($this->actingAs($admin)->get("/admin/leads/{$lead->id}")->assertOk()->inertiaProps()['activity']);
        $this->assertSame(5, $adminActivity->where('title', 'student-interest')->count());
        Mail::assertNothingOutgoing();
    }
}
