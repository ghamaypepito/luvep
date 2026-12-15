<?php

namespace App\Services\Reports;

use App\Models\Lead;
use App\Services\Immigration\VisaProgressService;

class ImmigrationVisaStatistics
{
    private const FIRST_YEAR = 2024;

    private const METRICS = ['lodged' => 0, 'approved' => 0, 'declined' => 0];

    public function __construct(private VisaProgressService $progress) {}

    public function forDashboard(): array
    {
        $today = now(ReportPeriod::TIMEZONE);
        $lastYear = max(2026, $today->year);
        $years = [];
        foreach (range(self::FIRST_YEAR, $lastYear) as $year) {
            $years[$year] = [
                'total' => self::METRICS,
                'months' => array_fill(1, 12, self::METRICS),
            ];
        }

        $firstDate = self::FIRST_YEAR.'-01-01';
        $endDate = ($lastYear + 1).'-01-01';
        $cases = Lead::immigrationCase()
            ->where(fn ($query) => $query
                ->where(fn ($lodged) => $lodged->where('inz_lodged_at', '>=', $firstDate)->where('inz_lodged_at', '<', $endDate))
                ->orWhere(fn ($decided) => $decided->whereIn('immigration_stage', VisaProgressService::DECISION_STAGES)
                    ->whereNotNull('stage_history')))
            ->select(['id', 'inz_lodged_at', 'immigration_stage', 'stage_history'])
            ->lazyById();

        foreach ($cases as $case) {
            // Use the calendar date displayed in Personal details.
            $this->count($years, 'lodged', $case->inz_lodged_at?->toDateString());

            $metric = match ($case->immigration_stage) {
                'Approved Visa' => 'approved',
                'Decline Visa' => 'declined',
                default => null,
            };
            if ($metric) {
                $this->count($years, $metric, $this->progress->currentStageEffectiveOn($case));
            }
        }

        return ['years' => $years, 'defaultYear' => max(self::FIRST_YEAR, $today->year), 'defaultMonth' => $today->month];
    }

    private function count(array &$years, string $metric, ?string $value): void
    {
        $date = ReportPeriod::eventDate($value);
        if ($date && isset($years[$date->year])) {
            $years[$date->year]['total'][$metric]++;
            $years[$date->year]['months'][$date->month][$metric]++;
        }
    }
}
