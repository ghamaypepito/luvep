<?php

namespace Tests\Feature\Education;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class EnglishStudentDetailsTest extends TestCase
{
    use RefreshDatabase;

    private const STUDENTS = '/portal/education/students';

    public function test_education_staff_can_save_and_clear_english_details_without_changing_other_fields(): void
    {
        $this->withoutVite();
        Mail::fake();
        $this->actingAs(User::factory()->create(['role' => 'education']));
        $lead = Lead::create([
            'first_name' => 'Test', 'last_name' => 'Student', 'is_student' => true,
            'english_stage' => 'PTE Review', 'english_assignee' => 'Paula',
            'education_stage' => 'School Enrolment', 'student_payment' => 'Existing payment',
        ]);
        $before = $lead->refresh()->getRawOriginal();
        $details = ['english_sessions' => 0, 'english_tutor' => 'Frances', 'english_payment' => 'Review + exam'];
        $url = self::STUDENTS."/{$lead->id}/english-details";

        $this->get(self::STUDENTS.'?tab=english')->assertInertia(fn ($page) => $page
            ->where('englishDetailsOptions.tutors', ['Paula', 'Frank', 'Frances', 'Emma'])
            ->where('englishDetailsOptions.payments', ['Review only', 'Review + exam'])
            ->where('students.0.english_sessions', null));
        $this->from(self::STUDENTS)->patch($url, $details)->assertRedirect(self::STUDENTS)->assertSessionHasNoErrors();
        $this->assertSame(array_replace($before, $details), $lead->refresh()->getRawOriginal());
        $this->get(self::STUDENTS.'?tab=english')->assertInertia(fn ($page) => $page
            ->where('students.0.english_sessions', 0)
            ->where('students.0.english_tutor', 'Frances')
            ->where('students.0.english_payment', 'Review + exam'));

        $this->patch($url, ['english_sessions' => 12, 'english_tutor' => null])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(array_replace($before, $details, ['english_sessions' => 12, 'english_tutor' => null]), $lead->refresh()->getRawOriginal());
        Mail::assertNothingOutgoing();
    }

    public function test_invalid_values_and_students_outside_the_english_queue_cannot_be_updated(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'education']));
        $student = Lead::create(['first_name' => 'English', 'last_name' => 'Student', 'english_stage' => 'DIY Review']);
        $url = self::STUDENTS."/{$student->id}/english-details";
        $this->patchJson($url, [
            'english_sessions' => -2, 'english_tutor' => 'DIY', 'english_payment' => 'Paid',
        ])->assertUnprocessable()->assertJsonValidationErrors(['english_sessions', 'english_tutor', 'english_payment']);
        $this->patchJson($url, ['english_sessions' => 2.5])->assertUnprocessable()->assertJsonValidationErrors('english_sessions');
        $this->assertNull($student->refresh()->english_sessions);

        $nonEnglish = Lead::create(['first_name' => 'Other', 'last_name' => 'Student', 'is_student' => true]);
        $this->patchJson(self::STUDENTS."/{$nonEnglish->id}/english-details", ['english_sessions' => 3])->assertNotFound();
        $this->patch(self::STUDENTS."/{$student->id}/english-archive", ['archived' => true])->assertRedirect();
        $this->patchJson($url, ['english_sessions' => 3])->assertNotFound();
    }

    public function test_sales_with_education_portal_access_cannot_see_or_edit_the_fields(): void
    {
        $this->withoutVite();
        $student = Lead::create(['first_name' => 'English', 'last_name' => 'Student', 'stage' => 'English Pro']);
        $url = self::STUDENTS."/{$student->id}/english-details";
        $this->actingAs(User::factory()->create(['role' => 'education']))->patch($url, ['english_tutor' => 'Emma'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs(User::factory()->create(['role' => 'sales', 'portal_access' => ['education']]));
        $this->get('/portal/sales/students')->assertInertia(fn ($page) => $page
            ->where('englishDetailsOptions', null)->missing('students.0.english_tutor'));
        $this->patchJson($url, ['english_tutor' => 'Frank'])->assertForbidden();
        $this->assertSame('Emma', $student->refresh()->english_tutor);
    }
}