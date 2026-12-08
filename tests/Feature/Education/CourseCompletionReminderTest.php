<?php

namespace Tests\Feature\Education;

use App\Mail\TemplatedMessage;
use App\Models\Lead;
use App\Models\Program;
use App\Models\School;
use App\Models\SchoolWorkspaceRecord;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CourseCompletionReminderTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'education:course-completion-reminders';

    private School $school;

    private Program $programme;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config()->set('education.course_completion_reminders.enabled', true);
        $this->travelTo(CarbonImmutable::parse('2027-02-27 20:00:00', 'UTC'));
        $this->school = School::create(['name' => 'Test School']);
        $this->programme = Program::create([
            'school_id' => $this->school->id, 'title' => 'Test Programme',
            'level' => 7, 'category' => 'bachelors', 'status' => 'draft',
        ]);
    }

    public function test_only_eligible_enrolments_send_once_to_each_staff_inbox(): void
    {
        $eligible = $this->enrolment('2027-03-31');
        $this->enrolment('2027-03-31', 'School Enrolment');
        $this->enrolment('2027-03-31', 'Course Ongoing');
        $this->enrolment('2027-03-31', 'Completed');
        $this->enrolment('2027-03-31', status: 'Withdrawn');
        $this->enrolment('2027-03-31', status: 'Deferred');
        $this->enrolment('2027-03-31', status: 'Completed');
        $this->enrolment('2027-04-01');
        $this->enrolment('2027-02-28');
        $this->enrolment(null);
        $this->enrolment('2027-03-31', isStudent: false);

        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->artisan(self::COMMAND)->assertSuccessful();

        Mail::assertSentCount(3);
        Mail::assertNothingQueued();
        foreach (['eireen@dimmigration.co', 'dev@luvep.com', 'dev@dimmigration.co'] as $recipient) {
            Mail::assertSent(TemplatedMessage::class, fn ($mail) => $mail->hasTo($recipient)
                && ! $mail->hasTo('student@example.test')
                && str_contains($mail->markdownBody, '31 March 2027')
                && str_contains($mail->markdownBody, 'Test Programme')
                && str_contains($mail->markdownBody, 'Test School')
                && str_contains($mail->markdownBody, "/portal/education/leads/{$eligible->lead_id}?nav=students"));
        }
        $this->assertDatabaseCount('education_course_completion_reminders', 3);
    }

    public function test_reminder_catches_up_for_an_upcoming_end_date_and_uses_the_corrected_date(): void
    {
        $enrolment = $this->enrolment('2027-03-10');
        $this->artisan(self::COMMAND)->assertSuccessful();
        $enrolment->update(['data' => ['status' => 'Currently Studying', 'ends_on' => '2027-04-04']]);
        $this->artisan(self::COMMAND)->assertSuccessful();
        Mail::assertSentCount(3);

        $this->travelTo(CarbonImmutable::parse('2027-03-04 09:00:00', 'Pacific/Auckland'));
        $this->artisan(self::COMMAND)->assertSuccessful();
        Mail::assertSentCount(6);
        $this->assertDatabaseHas('education_course_completion_reminders', [
            'enrolment_id' => $enrolment->id, 'ends_on' => '2027-04-04',
        ]);
    }

    public function test_disabled_reminders_do_not_send_or_claim_deliveries(): void
    {
        config()->set('education.course_completion_reminders.enabled', false);
        $this->enrolment('2027-03-31');
        $this->artisan(self::COMMAND)->assertSuccessful();
        Mail::assertNothingOutgoing();
        $this->assertDatabaseCount('education_course_completion_reminders', 0);
    }

    private function enrolment(?string $end, string $stage = 'Started Course', string $status = 'Currently Studying', bool $isStudent = true): SchoolWorkspaceRecord
    {
        $student = Lead::withoutEvents(fn () => Lead::create([
            'first_name' => 'Test', 'last_name' => 'Student', 'email' => 'student@example.test',
            'education_stage' => $stage, 'is_student' => $isStudent,
        ]));

        return SchoolWorkspaceRecord::create([
            'kind' => 'enrolment', 'lead_id' => $student->id, 'school_id' => $this->school->id,
            'program_id' => $this->programme->id, 'data' => ['status' => $status, 'ends_on' => $end],
        ]);
    }
}