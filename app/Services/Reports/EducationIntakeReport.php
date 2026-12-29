<?php

namespace App\Services\Reports;

use App\Models\Lead;
use Carbon\CarbonImmutable;

class EducationIntakeReport
{
    private const FIRST_REPORT_YEAR = 2025;

    private const ENROLMENT_STAGES = ['School Enrolment', 'Started Course'];

    public function build(): array
    {
        $today = CarbonImmutable::now('Pacific/Auckland');
        $emptyYear = [
            'months' => array_fill(0, 12, 0), 'started' => 0,
            'completed_months' => array_fill(0, 12, 0), 'completed' => 0,
            'enrolled' => 0, 'missing_school' => 0,
        ];
        $years = array_fill_keys(range(self::FIRST_REPORT_YEAR, $today->year), $emptyYear);
        $schools = [];
        $unscheduled = ['started' => 0, 'enrolled' => 0, 'completed' => 0];

        $students = EducationStageHistory::withEnrolmentEvidence(Lead::inStudentsRegister()->select([
            'id', 'school_id', 'student_school', 'education_stage', 'immigration_stage', 'english_stage',
            'status', 'stage_history', 'student_converted_at', 'student_converted_by',
        ]))
            ->with([
                'school:id,name',
                'studyPlans' => fn ($query) => $query->select(['id', 'lead_id', 'preferred_intake'])->oldest('id'),
            ])->lazyById();

        foreach ($students as $student) {
            $stage = strtolower(trim((string) StudentIntake::stage($student)));
            $started = $stage === 'started course';
            $completed = $stage === 'completed';
            $enrolled = $this->hasEnrolment($student, $today);
            [$bucket] = StudentIntake::bucket($student->studyPlans->first()?->preferred_intake);
            if ($bucket === '9999-99') {
                $unscheduled['started'] += (int) $started;
                $unscheduled['enrolled'] += (int) $enrolled;
                $unscheduled['completed'] += (int) $completed;

                continue;
            }

            [$year, $month] = array_map('intval', explode('-', $bucket));
            $years[$year] ??= $emptyYear;
            $years[$year]['months'][$month - 1] += (int) $started;
            $years[$year]['started'] += (int) $started;
            $years[$year]['completed_months'][$month - 1] += (int) $completed;
            $years[$year]['completed'] += (int) $completed;
            $years[$year]['enrolled'] += (int) $enrolled;
            $school = trim((string) StudentIntake::school($student));
            if ($school === '') {
                $years[$year]['missing_school'] += (int) $enrolled;

                continue;
            }

            $key = mb_strtolower($school);
            $schools[$key] ??= ['name' => $school, 'enrolled' => []];
            $schools[$key]['enrolled'][$year] = ($schools[$key]['enrolled'][$year] ?? 0) + (int) $enrolled;
        }

        ksort($years);
        uasort($schools, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));

        return [
            'current_year' => $today->year,
            'current_month' => $today->month,
            'years' => $years,
            'schools' => array_values($schools),
            'unscheduled' => $unscheduled,
        ];
    }

    private function hasEnrolment(Lead $student, CarbonImmutable $now): bool
    {
        $current = EducationStageHistory::label(trim((string) StudentIntake::stage($student)));
        if (in_array($current, self::ENROLMENT_STAGES, true)) {
            return true;
        }

        foreach (EducationStageHistory::recorded($student, $now) as $event) {
            if ($event['department'] === 'education' && in_array($event['stage'], self::ENROLMENT_STAGES, true)) {
                return true;
            }
        }

        return false;
    }
}
