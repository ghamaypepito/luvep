<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\Program;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ProgramProposalOptions
{
    public static function query(): Builder
    {
        return Program::with('school:id,name')->withAdditionalSchools();
    }

    public static function forLead(Lead $lead): Collection
    {
        $ids = $lead->proposed_program_ids ?? [];
        $programs = self::query()->whereIn('id', $ids)->get()->keyBy('id');
        $overrides = $lead->proposed_program_meta ?? [];

        return collect($ids)->map(fn ($id) => $programs->get($id))->filter()
            ->map(fn (Program $program) => [
                'title' => $program->title,
                'level' => $program->level,
                'price_text' => $program->price_text,
                'schools' => $program->proposalSchoolOptions($overrides[$program->id] ?? [])->all(),
            ])->values();
    }

    public static function describeSchool(array $school): string
    {
        $fees = collect($school['tuition_fees'] ?? [])
            ->filter(fn ($row) => is_numeric($row['amount'] ?? null))
            ->map(fn ($row) => trim(($row['label'] ?? '').' NZD '.number_format((float) $row['amount'], 2)))
            ->implode(', ');
        if (is_numeric($school['tuition_fee'] ?? null)) {
            $fees = 'NZD '.number_format((float) $school['tuition_fee'], 2);
        }

        return implode(' · ', array_filter([
            $school['name'],
            $fees ? 'Tuition: '.$fees : null,
            filled($school['intake_months'] ?? null) ? 'Intake: '.$school['intake_months'] : null,
            filled($school['location'] ?? null) ? 'Campus: '.$school['location'] : null,
            filled($school['specialization'] ?? null) ? 'Specialization: '.$school['specialization'] : null,
        ]));
    }
}
