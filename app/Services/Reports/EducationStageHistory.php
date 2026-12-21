<?php

namespace App\Services\Reports;

use App\Models\Lead;
use App\Models\SchoolWorkspaceRecord;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

class EducationStageHistory
{
    private const ENROLMENT = 'School Enrolment';

    public static function withEnrolmentEvidence(Builder $query): Builder
    {
        if (SchoolWorkspaceRecord::available()) {
            $query->addSelect(['first_recorded_enrolment_at' => SchoolWorkspaceRecord::query()
                ->selectRaw('MIN(created_at)')
                ->whereColumn('lead_id', 'leads.id')
                ->where('kind', 'enrolment')]);
        }

        return $query;
    }

    public static function label(?string $stage): ?string
    {
        return match (mb_strtolower(trim($stage ?? ''))) {
            'school enrolment', 'school enrollment' => self::ENROLMENT,
            default => $stage,
        };
    }

    /** @return array<int, array{stage: string, department: string, at: CarbonImmutable}> */
    public static function recorded(Lead $lead, CarbonImmutable $now): array
    {
        $events = [];
        foreach ((array) $lead->stage_history as $entry) {
            if (! is_array($entry)
                || ! in_array($entry['department'] ?? null, ['education', 'english', 'immigration'], true)
                || ! is_string($entry['stage'] ?? null)) {
                continue;
            }
            $stage = trim($entry['stage']);
            $at = ReportPeriod::eventDate($entry['at'] ?? null);
            if ($stage === '' || mb_strlen($stage) > 255 || ! $at || $at->gt($now)) {
                continue;
            }
            $department = $entry['department'];
            $stage = $department === 'education' ? self::label($stage) : $stage;
            $key = $department.'|'.$stage.'|'.$at->format('U.u');
            $previous = $events[$key] ?? [];
            $events[$key] = [
                'stage' => $stage, 'department' => $department, 'at' => $at,
                'actor' => $entry['by_id'] ?? null,
                'selected_at_intake' => ! empty($entry['selected_at_intake']) || ! empty($previous['selected_at_intake']),
            ];
        }
        uasort($events, fn ($a, $b) => $a['at'] <=> $b['at']);

        $education = array_filter($events, fn ($event) => $event['department'] === 'education');
        $firstKey = array_key_first($education);
        [$initial, $next] = array_pad(array_values($education), 2, null);
        if ($initial && $next && self::isCorrectedLegacyDefault($lead, $initial, $next)) {
            unset($events[$firstKey]);
        }

        return array_values($events);
    }

    private static function isCorrectedLegacyDefault(Lead $lead, array $initial, array $next): bool
    {
        // Older intake could seed School Enrolment automatically. Omit only an
        // unconfirmed seed logged with conversion itself and corrected by the
        // same staff member to an earlier stage on that reporting day.
        $converted = ReportPeriod::eventDate($lead->student_converted_at);
        if ($initial['stage'] !== self::ENROLMENT || $initial['selected_at_intake'] || ! $converted
            || $initial['at']->getTimestamp() !== $converted->getTimestamp()
            || ! $lead->student_converted_by || (int) $initial['actor'] !== (int) $lead->student_converted_by
            || (int) $next['actor'] !== (int) $lead->student_converted_by
            || ! $next['at']->isSameDay($converted)) {
            return false;
        }

        $enrolmentIndex = array_search(self::ENROLMENT, Lead::EDUCATION_STAGES, true);
        $nextIndex = array_search($next['stage'], Lead::EDUCATION_STAGES, true);
        $recordedEnrolment = ReportPeriod::eventDate($lead->first_recorded_enrolment_at);

        return $nextIndex !== false && $nextIndex < $enrolmentIndex
            && (! $recordedEnrolment || $recordedEnrolment->gt($next['at']));
    }
}
