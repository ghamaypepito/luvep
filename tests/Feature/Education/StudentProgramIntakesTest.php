<?php

namespace Tests\Feature\Education;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class StudentProgramIntakesTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'English for Academic Purposes';

    private const B = 'Master of Education';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actingAs(User::factory()->create(['role' => 'education']));
        Mail::fake();
        Notification::fake();
        Bus::fake();
        Http::preventStrayRequests();
    }

    private function payload(array $extra = []): array
    {
        return array_merge(['first_name' => 'Synthetic', 'last_name' => 'Student', 'email' => 'programs@example.test',
            'phone' => '+64000000000', 'education_stage' => 'School Enrolment',
            'program_text' => self::A.' · '.self::B, 'program_schools' => ['School A', 'School B'],
            'program_intakes' => [['program' => self::A, 'intake' => '2027-02-17'], ['program' => self::B, 'intake' => '2027-07-12']],
            'intake' => '2027-02-17'], $extra);
    }

    private function existing(?array $intakes = null, string $intake = '2027-02-17'): Lead
    {
        $lead = Lead::create(['first_name' => 'Synthetic', 'last_name' => 'Student', 'email' => 'programs@example.test',
            'phone' => '+64000000000', 'is_student' => true, 'education_stage' => 'School Enrolment',
            'education_notes' => ['keep' => 'original', 'actual_course_started_on' => '2026-09-03']]);
        $lead->studyPlans()->create(['qualification_level' => '', 'preferred_course' => self::A.' · '.self::B,
            'preferred_intake' => $intake, 'program_schools' => ['School A', 'School B'], 'program_intakes' => $intakes]);

        return $lead;
    }

    public function test_expanded_details_save_only_study_fields_and_share_them_with_the_profile(): void
    {
        $lead = $this->existing($this->payload()['program_intakes']);
        $lead->updateQuietly([
            'english_stage' => 'PTE Review',
            'immigration_stage' => 'Visa Lodged',
            'student_comments' => 'Original comment',
            'student_payment' => 'NZD 450',
        ]);
        $school = \App\Models\School::create(['name' => 'Updated School']);
        $url = "/portal/education/students/{$lead->id}/study-details";
        $rows = [['program' => self::A, 'intake' => '2027-02-17'], ['program' => self::B, 'intake' => '2027-09-01']];
        $this->post($url, [
            'program_text' => self::A.' · '.self::B,
            'program_schools' => ['Updated School', 'School B'],
            'program_intakes' => $rows, 'school_id' => $school->id, 'school_text' => 'Updated School · School B',
            'english_test' => 'IELTS', 'english_test_taken' => true, 'english_test_score' => 6.5,
            'actual_course_started_on' => '2027-02-20',
            'education_stage' => 'Endorsed to Immigration', 'first_name' => 'Must not change',
            'comments' => 'Must not change', 'payment' => 'Must not change',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $fresh = $lead->fresh();
        $this->assertSame('Synthetic', $fresh->first_name);
        $this->assertSame('School Enrolment', $fresh->education_stage);
        $this->assertSame('PTE Review', $fresh->english_stage);
        $this->assertSame('Visa Lodged', $fresh->immigration_stage);
        $this->assertSame($lead->stage_history, $fresh->stage_history);
        $this->assertSame('NZD 450', $fresh->student_payment);
        $this->assertSame('Original comment', $fresh->student_comments);
        $this->assertSame(['keep' => 'original', 'actual_course_started_on' => '2027-02-20'], $fresh->education_notes);

        $row = $this->get('/portal/education/students')->assertOk()->inertiaProps()['students'][0];
        $this->assertSame($rows, $row['program_intakes']);
        $this->assertSame('Updated School', $row['school_name']);
        $this->assertSame('IELTS', $row['english_test']);
        $this->assertTrue($row['english_test_taken']);
        $this->assertSame('6.5', (string) $row['english_test_score']);

        foreach (['First new comment', 'Second new comment'] as $comment) {
            $this->post("/portal/education/leads/{$lead->id}/notes", ['body' => $comment])->assertSessionHasNoErrors();
        }
        $this->getJson("/admin/leads/{$lead->id}/notes")->assertOk()->assertJsonCount(2, 'notes');
        $profile = $this->get("/portal/education/leads/{$lead->id}?nav=students")->assertOk()->inertiaProps();
        $this->assertSame($rows, $profile['lead']['study_plans'][0]['program_intakes']);
        $this->assertSame('IELTS', $profile['lead']['study_plans'][0]['english_test_type']);
        $this->assertSame('Original comment', $profile['lead']['student_comments']);
        $this->assertEqualsCanonicalizing(['First new comment', 'Second new comment'], array_column($profile['notes'], 'body'));
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    public function test_expanded_details_reject_bad_dates_and_lead_roles_without_partial_writes(): void
    {
        $lead = $this->existing($this->payload()['program_intakes']);
        $url = "/portal/education/students/{$lead->id}/study-details";
        $before = $lead->studyPlans()->sole()->getAttributes();
        $this->postJson($url, [
            'english_test' => 'PTE', 'actual_course_started_on' => '2027-01-01',
            'program_intakes' => [['program' => self::A, 'intake' => '2027-02-30'], ['program' => self::B, 'intake' => null]],
        ])->assertUnprocessable();
        $this->assertSame($before, $lead->studyPlans()->sole()->getAttributes());
        $this->assertSame('2026-09-03', $lead->fresh()->education_notes['actual_course_started_on']);

        $this->actingAs(User::factory()->create(['role' => 'lead', 'lead_id' => $lead->id]));
        $response = $this->postJson($url, ['english_test' => 'PTE']);
        $this->assertContains($response->getStatusCode(), [302, 403]);
        $this->assertSame($before, $lead->studyPlans()->sole()->getAttributes());
    }

    public function test_create_and_listing_round_trip_distinct_program_dates(): void
    {
        $this->post('/portal/education/students', $this->payload())->assertRedirect()->assertSessionHasNoErrors()->assertSessionMissing('error');
        $lead = Lead::where('email', 'programs@example.test')->sole();
        $plan = $lead->studyPlans()->sole();
        $this->assertSame($this->payload()['program_intakes'], $plan->program_intakes);
        $this->assertSame('2027-02-17', $plan->preferred_intake);
        $this->assertSame(['School A', 'School B'], $plan->program_schools);
        $this->get('/portal/education/students')->assertOk()->assertInertia(fn ($page) => $page
            ->where('students.0.program_intakes', $this->payload()['program_intakes'])
            ->where('students.0.intake', '2027-02-17'));
    }

    public function test_edit_secondary_date_clear_and_reorder_keep_program_associations_and_other_data(): void
    {
        $lead = $this->existing($this->payload()['program_intakes']);
        $second = $lead->studyPlans()->create(['qualification_level' => '', 'preferred_course' => 'Untouched separate plan', 'preferred_intake' => '2028-01-01']);
        $url = '/portal/education/students/'.$lead->id.'/update';
        $entries = [['program' => self::A, 'intake' => '2027-02-17'], ['program' => self::B, 'intake' => '2027-08-01']];
        $this->post($url, $this->payload(['program_intakes' => $entries]))->assertSessionHasNoErrors()->assertSessionMissing('error');
        $plan = $lead->studyPlans()->first();
        $this->assertSame($entries, $plan->program_intakes);
        $this->assertSame('2027-02-17', $plan->preferred_intake);
        $this->assertSame(['keep' => 'original', 'actual_course_started_on' => '2026-09-03'], $lead->fresh()->education_notes);
        $this->assertSame('2028-01-01', $second->fresh()->preferred_intake);
        $reversed = array_reverse($entries);
        $this->post($url, $this->payload(['program_text' => self::B.' · '.self::A, 'program_schools' => ['School B', 'School A'], 'program_intakes' => $reversed]))->assertSessionHasNoErrors();
        $this->assertSame($reversed, $plan->fresh()->program_intakes);
        $this->assertSame('2027-08-01', $plan->fresh()->preferred_intake);
        $reversed[0]['intake'] = null;
        $this->post($url, $this->payload(['program_text' => self::B.' · '.self::A, 'program_intakes' => $reversed]))->assertSessionHasNoErrors();
        $this->assertNull($plan->fresh()->preferred_intake);
        $this->assertSame('2027-02-17', $plan->fresh()->program_intakes[1]['intake']);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    public function test_legacy_requests_preserve_other_dates_and_do_not_copy_a_shared_intake_to_second_program(): void
    {
        $lead = $this->existing($this->payload()['program_intakes']);
        $payload = $this->payload(['intake' => '2027-03-01']);
        unset($payload['program_intakes']);
        $this->post('/portal/education/students/'.$lead->id.'/update', $payload)->assertSessionHasNoErrors();
        $plan = $lead->studyPlans()->first();
        $this->assertSame('2027-03-01', $plan->preferred_intake);
        $this->assertSame('2027-03-01', $plan->program_intakes[0]['intake']);
        $this->assertSame('2027-07-12', $plan->program_intakes[1]['intake']);
        unset($payload['intake'], $payload['program_text']);
        $this->post('/portal/education/students/'.$lead->id.'/update', $payload)->assertSessionHasNoErrors();
        $this->assertSame($plan->program_intakes, $plan->fresh()->program_intakes);
    }

    public function test_original_undated_or_free_text_intake_is_preserved_without_inventing_dates(): void
    {
        $lead = $this->existing(null, 'November 2027');
        $rows = [['program' => self::A, 'intake' => 'November 2027'], ['program' => self::B, 'intake' => '2028-02-01']];
        $this->post('/portal/education/students/'.$lead->id.'/update', $this->payload(['program_intakes' => $rows]))->assertSessionHasNoErrors()->assertSessionMissing('error');
        $plan = $lead->studyPlans()->first();
        $this->assertSame('November 2027', $plan->preferred_intake);
        $this->assertSame($rows, $plan->program_intakes);
        $rows[0]['intake'] = '2027-11-15';
        $rows[1]['intake'] = null;
        $this->post('/portal/education/students/'.$lead->id.'/update', $this->payload(['program_intakes' => $rows]))->assertSessionHasNoErrors();
        $this->assertSame('2027-11-15', $plan->fresh()->preferred_intake);
        $this->assertNull($plan->fresh()->program_intakes[1]['intake']);
    }

    public function test_invalid_dates_wrong_programs_duplicates_and_incomplete_lists_rollback_all_writes(): void
    {
        $lead = $this->existing($this->payload()['program_intakes']);
        $before = $lead->fresh()->getAttributes();
        $plan = $lead->studyPlans()->first();
        $planBefore = $plan->getAttributes();
        $good = $this->payload()['program_intakes'];
        $invalid = [
            [['program' => self::A, 'intake' => '2027-02-30'], $good[1]],
            [['program' => self::A, 'intake' => 'November 2027'], $good[1]],
            [['program' => 'Different program', 'intake' => '2027-02-17'], $good[1]],
            [$good[0], $good[0]], [$good[0]],
        ];
        foreach ($invalid as $rows) {
            $this->postJson('/portal/education/students/'.$lead->id.'/update', $this->payload(['first_name' => 'Must not save', 'program_intakes' => $rows]))->assertUnprocessable();
            $this->assertSame($before, $lead->fresh()->getAttributes());
            $this->assertSame($planBefore, $plan->fresh()->getAttributes());
        }
        $this->postJson('/portal/education/students', $this->payload(['email' => 'invalid@example.test', 'program_intakes' => $invalid[0]]))->assertUnprocessable();
        $this->assertDatabaseMissing('leads', ['email' => 'invalid@example.test']);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    public function test_link_existing_person_saves_both_dates_and_keeps_legacy_context(): void
    {
        $lead = Lead::create(['first_name' => 'Synthetic', 'last_name' => 'Student', 'email' => 'programs@example.test',
            'phone' => '+64000000000', 'education_notes' => ['keep' => 'original']]);
        $this->post('/portal/education/students/link-existing', $this->payload(['lead_id' => $lead->id]))->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame($this->payload()['program_intakes'], $lead->studyPlans()->sole()->program_intakes);
        $this->assertSame(['keep' => 'original'], $lead->fresh()->education_notes);
        $this->assertDatabaseCount('leads', 1);
    }

    public function test_legacy_plan_writers_keep_current_dates_in_course_order(): void
    {
        $plan = $this->existing($this->payload()['program_intakes'])->studyPlans()->sole();
        $plan->update(['preferred_intake' => '2027-04-01']);
        $this->assertSame('2027-04-01', $plan->fresh()->program_intakes[0]['intake']);

        $plan->update(['preferred_course' => self::B]);
        $b = ['program' => self::B, 'intake' => '2027-07-12'];
        $this->assertSame([$b], $plan->fresh()->program_intakes);
        $this->assertSame($b['intake'], $plan->fresh()->preferred_intake);
        $plan->update(['preferred_course' => self::B.' · '.self::A]);
        $this->assertSame([$b, ['program' => self::A, 'intake' => null]], $plan->fresh()->program_intakes);
        $plan->update(['preferred_course' => null]);
        $this->assertSame([], $plan->fresh()->program_intakes);
        $this->assertNull($plan->fresh()->preferred_intake);
    }

    public function test_legacy_edit_can_explicitly_select_the_previous_primary_date_for_a_new_first_program(): void
    {
        $lead = $this->existing($this->payload()['program_intakes']);
        $data = $this->payload(['program_text' => self::B]);
        unset($data['program_intakes']);
        $this->post('/portal/education/students/'.$lead->id.'/update', $data)->assertSessionHasNoErrors();
        $plan = $lead->studyPlans()->sole();
        $this->assertSame([['program' => self::B, 'intake' => $data['intake']]], $plan->program_intakes);
        $this->assertSame($data['intake'], $plan->preferred_intake);
    }

    public function test_removing_all_programs_also_removes_their_primary_date(): void
    {
        $lead = $this->existing($this->payload()['program_intakes']);
        $data = $this->payload(['program_text' => null, 'program_intakes' => []]);
        unset($data['intake']);
        $this->post('/portal/education/students/'.$lead->id.'/update', $data)->assertSessionHasNoErrors();
        $plan = $lead->studyPlans()->sole();
        $this->assertSame([], $plan->program_intakes);
        $this->assertNull($plan->preferred_intake);
    }

    public function test_linking_blank_dates_preserves_a_preexisting_shared_intake(): void
    {
        $lead = $this->existing(null, 'November 2027');
        $lead->update(['is_student' => false]);
        $rows = [['program' => self::A, 'intake' => null], ['program' => self::B, 'intake' => '2028-01-01']];
        $this->post('/portal/education/students/link-existing', $this->payload([
            'lead_id' => $lead->id, 'intake' => '', 'program_intakes' => $rows,
        ]))->assertSessionHasNoErrors()->assertSessionMissing('error');
        $rows[0]['intake'] = 'November 2027';
        $plan = $lead->studyPlans()->sole();
        $this->assertSame('November 2027', $plan->preferred_intake);
        $this->assertSame($rows, $plan->program_intakes);
    }

    public function test_linking_an_english_test_preserves_existing_mapped_dates(): void
    {
        $lead = $this->existing($this->payload()['program_intakes']);
        $lead->update(['is_student' => false]);
        $data = $this->payload(['lead_id' => $lead->id, 'program_text' => '', 'intake' => '', 'english_test' => 'IELTS']);
        unset($data['program_intakes']);
        $this->post('/portal/education/students/link-existing', $data)->assertSessionHasNoErrors()->assertSessionMissing('error');
        $plan = $lead->studyPlans()->sole();
        $this->assertSame($this->payload()['program_intakes'], $plan->program_intakes);
        $this->assertSame('2027-02-17', $plan->preferred_intake);
    }

    public function test_ungranted_roles_cannot_save_new_program_dates(): void
    {
        $lead = $this->existing();
        foreach (['lead', 'agent', 'finance'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))
                ->postJson('/portal/education/students/'.$lead->id.'/update', $this->payload())->assertForbidden();
        }
        $this->assertNull($lead->studyPlans()->first()->program_intakes);
    }
}
