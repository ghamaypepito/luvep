<?php

namespace App\Services\Reports;

use App\Models\Lead;

class EducationIntakeReport
{
    private const YEARS = [2025, 2026];

    private const ENROLMENT_STAGES = ['school enrolment', 'school enrollment', 'started course'];

    public function build(): array
    {
        $years = array_fill_keys(self::YEARS, [
            'months' => array_fill(0, 12, 0), 'started' => 0, 'enrolled' => 0, 'missing_school' => 0,
        ]);
        $schools = [];
        $unscheduled = ['started' => 0, 'enrolled' => 0];

        $students = Lead::inStudentsRegister()
            ->select(['id', 'school_id', 'student_school', 'education_stage', 'immigration_stage', 'english_stage', 'status', 'stage_history'])
            ->with([
                'school:id,name',
                'studyPlans' => fn ($query) => $query->select(['id', 'lead_id', 'preferred_intake'])->oldest('id'),
            ])->lazyById();

        foreach ($students as $student) {
            $stage = strtolower(trim((string) StudentIntake::stage($student)));
            $started = $stage === 'started course';
            $enrolled = $this->hasEnrolment($student, $stage);
            [$bucket] = StudentIntake::bucket($student->studyPlans->first()?->preferred_intake);
            if ($bucket === '9999-99') {
                $unscheduled['started'] += (int) $started;
                $unscheduled['enrolled'] += (int) $enrolled;

                continue;
            }

            [$year, $month] = array_map('intval', explode('-', $bucket));
            if (! isset($years[$year])) {
                continue;
            }

            $years[$year]['months'][$month - 1] += (int) $started;
            $years[$year]['started'] += (int) $started;
            $years[$year]['enrolled'] += (int) $enrolled;
            $school = trim((string) StudentIntake::school($student));
            if ($school === '') {
                $years[$year]['missing_school'] += (int) $enrolled;

                continue;
            }

            $key = mb_strtolower($school);
            $schools[$key] ??= ['name' => $school, 'enrolled' => array_fill_keys(self::YEARS, 0)];
            $schools[$key]['enrolled'][$year] += (int) $enrolled;
        }

        uasort($schools, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));

        return ['years' => $years, 'schools' => array_values($schools), 'unscheduled' => $unscheduled];
    }

    private function hasEnrolment(Lead $student, string $stage): bool
    {
        if (in_array($stage, self::ENROLMENT_STAGES, true)) {
            return true;
        }

        foreach ((array) $student->stage_history as $event) {
            if (is_array($event) && ($event['department'] ?? null) === 'education'
                && in_array(strtolower(trim((string) ($event['stage'] ?? ''))), self::ENROLMENT_STAGES, true)) {
                return true;
            }
        }

        return false;
    }
}
