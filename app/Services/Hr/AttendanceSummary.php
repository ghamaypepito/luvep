<?php

namespace App\Services\Hr;

use App\Models\DtrEntry;
use App\Models\DtrSetting;

/** Shared presentation totals for the legacy and HR Recent days tables. */
class AttendanceSummary
{
    public static function make(DtrEntry $entry, ?DtrSetting $setting, ?array $totals = null): array
    {
        $minutes = static function ($value) {
            if (! $value) {
                return null;
            }$parts = explode(':', $value);

            return (int) $parts[0] * 60 + (int) $parts[1];
        };
        $net = null;
        if ($entry->time_source === 'live' && $totals !== null) {
            $net = round($totals['working_seconds'] / 3600, 2);
        } elseif ($entry->time_in && $entry->time_out) {
            $from = $minutes($entry->time_in);
            $to = $minutes($entry->time_out);
            if ($to <= $from) {
                $to += 1440;
            }$hours = ($to - $from) / 60;
            $net = round($hours - ($hours >= (float) ($setting?->break_after ?? 6) ? (float) ($setting?->break_hours ?? 1) : 0), 2);
        }
        $day = $setting?->scheduleForDate($entry->work_date) ?? ['working' => true, 'in' => null];
        $attendance = null;
        if ($setting?->schedule_type === 'flexi') {
            $attendance = $entry->time_in ? 'Flexi' : null;
        } elseif ($day['working'] && $entry->time_in && $day['in']) {
            $attendance = $minutes($entry->time_in) <= $minutes($day['in']) + (int) ($setting?->grace_mins ?? 10) ? 'On Time' : 'Late';
        }
        $tasks = collect($entry->tasks ?? []);

        return ['day' => $entry->work_date->format('D'), 'net_hrs' => $net, 'variance' => $net === null ? null : round($net - (float) ($setting?->std_hours ?? 8), 2), 'attendance' => $attendance,
            'tasks_count' => $tasks->filter(fn ($task) => trim((string) ($task['task'] ?? $task['description'] ?? '')) !== '' && ($task['status'] ?? '') !== 'todo')->count(),
            'open_count' => $tasks->filter(fn ($task) => trim((string) ($task['pending'] ?? '')) !== '' || (in_array($task['status'] ?? '', ['todo', 'in_progress', 'carried_over', 'carry'], true) && trim((string) ($task['task'] ?? $task['description'] ?? '')) !== ''))->count()];
    }
}
