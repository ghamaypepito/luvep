<?php

namespace App\Services\Reports;

use App\Models\Lead;
use Carbon\CarbonImmutable;

class StudentIntake
{
    public static function stage(Lead $student): ?string
    {
        return $student->education_stage ?: ($student->immigration_stage ?: ($student->english_stage ?: $student->status));
    }

    public static function school(Lead $student): ?string
    {
        return $student->school?->name ?: $student->student_school;
    }

    /** @return array{0:string,1:string,2:?string} */
    public static function bucket(?string $intake): array
    {
        $intake = trim((string) $intake);
        if ($intake === '') {
            return ['9999-99', 'Unscheduled', null];
        }

        $date = date_parse($intake);
        if (! is_int($date['year']) || ! is_int($date['month']) || $date['warning_count'] || $date['error_count'] || isset($date['relative'])) {
            return ['9999-99', 'Unscheduled', $intake];
        }

        $month = CarbonImmutable::create($date['year'], $date['month'], 1);

        return [$month->format('Y-m'), $month->format('F Y'), $intake];
    }
}
