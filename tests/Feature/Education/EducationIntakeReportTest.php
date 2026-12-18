<?php

namespace Tests\Feature\Education;

use App\Models\Lead;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EducationIntakeReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_intake_year_totals_reconcile_with_monitoring_and_enrolment_records(): void
    {
        $this->travelTo(now('Pacific/Auckland')->setDate(2026, 12, 12));
        $this->withoutVite();
        $school = School::create(['name' => 'Example Polytechnic']);
        $started = $this->student('Started Course', '2025-01-10', 'Old school name', ['school_id' => $school->id]);
        $started->studyPlans()->create(['qualification_level' => '', 'preferred_intake' => '2026-08-01']);
        $this->student('Started Course', '2025-01-14');
        $this->student('Unconditional Offer', '2025-10-01', 'example polytechnic', [
            'stage_history' => [
                ['department' => 'education', 'stage' => 'School Enrolment', 'at' => '2025-09-12T08:00:00Z'],
                ['department' => 'education', 'stage' => 'School Enrolment', 'at' => '2025-09-13T08:00:00Z'],
            ],
        ]);
        $this->student('Unconditional Offer', '2025-05-01', 'Offers Only College');
        $this->student('Started Course', 'February 2026', 'Example Polytechnic');
        $this->student('School Enrollment', '2026-03-01', 'Harbour College');
        $this->student('Conditional Offer', '2026-02-10', 'Harbour College');
        $this->student('Started Course', '2026-06-01', 'Harbour College');
        $this->student('Started Course', '2027-01-01', 'Example Polytechnic');
        $this->student('Started Course', 'November', 'Example Polytechnic');
        $this->student('Started Course', null);
        $this->student('Started Course', '2026-02-30');
        Lead::create(['first_name' => 'Outside', 'last_name' => 'Register', 'is_student' => false, 'education_stage' => 'Started Course'])
            ->studyPlans()->create(['qualification_level' => '', 'preferred_intake' => '2025-01-01']);

        $this->actingAs(User::factory()->create(['role' => 'education']));
        $monitoring = collect($this->get('/portal/education/students/intake-monitoring')->assertOk()->inertiaProps()['students']);
        $report = $this->get('/portal/education/reports?preset=today')->assertOk()->inertiaProps()['intakeReport'];
        $this->assertSame($report, $this->get('/portal/education/reports?preset=all')->assertOk()->inertiaProps()['intakeReport']);

        $this->assertSame(2026, $report['current_year']);
        $this->assertSame(12, $report['current_month']);
        $this->assertSame([2025, 2026, 2027], array_keys($report['years']));
        foreach ($report['years'] as $year => $counts) {
            $this->assertCount(12, $counts['months']);
            foreach ($counts['months'] as $month => $count) {
                $bucket = sprintf('%d-%02d', $year, $month + 1);
                $this->assertSame($monitoring->where('month_key', $bucket)->where('status', 'Started Course')->pluck('id')->unique()->count(), $count);
            }
            $this->assertSame($year === 2027 ? 1 : 2, $counts['started']);
            $this->assertSame($year === 2027 ? 1 : 3, $counts['enrolled']);
        }
        $this->assertSame(2, $report['years'][2025]['months'][0]);
        $this->assertSame(1, $report['years'][2026]['months'][1]);
        $this->assertSame(1, $report['years'][2026]['months'][5]);
        $this->assertSame(0, $report['years'][2026]['months'][7]);
        $this->assertSame(1, $report['years'][2025]['missing_school']);
        $this->assertSame(0, $report['years'][2026]['missing_school']);
        $this->assertSame([
            ['name' => 'Example Polytechnic', 'enrolled' => [2025 => 2, 2026 => 1, 2027 => 1]],
            ['name' => 'Harbour College', 'enrolled' => [2026 => 2]],
            ['name' => 'Offers Only College', 'enrolled' => [2025 => 0]],
        ], $report['schools']);
        $this->assertSame(3, $monitoring->where('month_key', '9999-99')->where('status', 'Started Course')->count());
        $this->assertSame(['started' => 3, 'enrolled' => 3, 'completed' => 0], $report['unscheduled']);
    }

    public function test_completed_course_counts_follow_the_intake_monitoring_month_and_current_stage(): void
    {
        $this->travelTo(now('Pacific/Auckland')->setDate(2026, 12, 12));
        $this->withoutVite();

        $student = $this->student('Completed', '2025-03-24', null, [
            'stage_history' => [
                ['department' => 'education', 'stage' => 'Completed', 'at' => '2026-01-01T00:00:00Z'],
            ],
        ]);
        $student->studyPlans()->create(['qualification_level' => '', 'preferred_intake' => '2026-08-01']);
        $this->student('Completed', '2025-03-01');
        $this->student('Completed', '2024-12-02');
        $this->student('Completed', 'February 2026');
        $this->student('Completed', null);
        $this->student('Course Ongoing', '2025-03-24');
        $this->student('Started Course', '2025-03-24');

        $this->actingAs(User::factory()->create(['role' => 'education']));
        $monitoring = collect($this->get('/portal/education/students/intake-monitoring')->assertOk()->inertiaProps()['students']);
        $report = $this->get('/portal/education/reports')->assertOk()->inertiaProps()['intakeReport'];

        foreach ($report['years'] as $year => $counts) {
            $this->assertCount(12, $counts['completed_months']);
            foreach ($counts['completed_months'] as $month => $count) {
                $bucket = sprintf('%d-%02d', $year, $month + 1);
                $this->assertSame($monitoring->where('month_key', $bucket)->where('status', 'Completed')->count(), $count);
            }
            $this->assertSame(array_sum($counts['completed_months']), $counts['completed']);
        }
        $this->assertSame(1, $report['years'][2024]['completed_months'][11]);
        $this->assertSame(2, $report['years'][2025]['completed_months'][2]);
        $this->assertSame(1, $report['years'][2026]['completed_months'][1]);
        $this->assertSame(1, $report['years'][2025]['started']);
        $this->assertSame(1, $report['unscheduled']['completed']);
    }

    public function test_new_calendar_year_is_available_before_it_has_intakes(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-31T11:01:00Z'));
        $this->withoutVite();
        $this->actingAs(User::factory()->create(['role' => 'education']));

        $report = $this->get('/portal/education/reports')->assertOk()->inertiaProps()['intakeReport'];

        $this->assertSame(2027, $report['current_year']);
        $this->assertSame(1, $report['current_month']);
        $this->assertSame([2025, 2026, 2027], array_keys($report['years']));
        $this->assertSame(0, $report['years'][2027]['started']);
    }

    private function student(string $stage, ?string $intake, ?string $school = null, array $extra = []): Lead
    {
        $student = Lead::create($extra + [
            'first_name' => 'Synthetic', 'last_name' => 'Student', 'is_student' => true,
            'education_stage' => $stage, 'student_school' => $school,
        ]);
        if ($intake !== null) {
            $student->studyPlans()->create(['qualification_level' => '', 'preferred_intake' => $intake]);
        }

        return $student;
    }
}
