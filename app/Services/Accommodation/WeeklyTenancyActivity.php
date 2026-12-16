<?php

namespace App\Services\Accommodation;

use App\Models\AccommodationMoveOut;
use App\Models\EoiSubmission;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\ReportWeek;

class WeeklyTenancyActivity
{
    public static function forWeek(ReportWeek $week): array
    {
        $start = $week->start->toDateString();
        $end = $week->end->toDateString();

        $moveIns = EoiSubmission::withTrashed()
            ->with(['convertedTenant' => fn ($query) => $query->withTrashed()->with('property'), 'property'])
            ->where('status', 'moved_in')
            ->whereNotNull('converted_to_tenant_id')
            ->where('move_in_date', '>=', $start)->where('move_in_date', '<', $end)
            ->orderByDesc('move_in_date')->orderByDesc('id')
            ->get()
            ->map(fn (EoiSubmission $moveIn) => [
                'id' => $moveIn->id,
                'tenant' => $moveIn->convertedTenant?->display_name ?? $moveIn->full_legal_name,
                'property' => $moveIn->property?->address ?: ($moveIn->property?->name ?? $moveIn->convertedTenant?->property?->name),
                'date' => $moveIn->move_in_date->toDateString(),
                'status' => 'Completed',
                'tenant_url' => $moveIn->convertedTenant ? route('portal.accommodation.tenants.show', $moveIn->convertedTenant) : null,
            ])->all();

        $closedRecords = AccommodationMoveOut::with(['tenant', 'property'])
            ->whereNotNull('accommodation_move_outs.closed_at');

        $moveOuts = (clone $closedRecords)
            ->where('decision', 'move_out')
            ->whereDoesntHave('events', fn ($events) => $events->where('action', 'pathway_closed'))
            ->where('move_out_on', '>=', $start)->where('move_out_on', '<', $end)
            ->orderByDesc('move_out_on')->orderByDesc('id')
            ->get()
            ->map(fn (AccommodationMoveOut $record) => self::row($record, $record->move_out_on->toDateString()))
            ->all();

        $renewals = $closedRecords
            ->join('accommodation_move_out_events as completion', 'completion.move_out_id', '=', 'accommodation_move_outs.id')
            ->join('tenant_documents as agreement', 'agreement.id', '=', 'completion.details->tenant_document_id')
            ->where('accommodation_move_outs.decision', 'renewal')
            ->where('completion.action', 'complete_renewal')
            ->where('agreement.category', 'tenancy_agreement')
            ->whereColumn('agreement.tenant_id', 'accommodation_move_outs.tenant_id')
            ->where('agreement.created_at', '>=', $week->start->utc())
            ->where('agreement.created_at', '<', $week->end->utc())
            ->orderByDesc('agreement.created_at')->orderByDesc('accommodation_move_outs.id')
            ->withCasts(['agreement_saved_at' => 'immutable_datetime'])
            ->get(['accommodation_move_outs.*', 'agreement.created_at as agreement_saved_at'])
            ->map(fn (AccommodationMoveOut $record) => self::row(
                $record,
                $record->agreement_saved_at->setTimezone(ReportPeriod::TIMEZONE)->toDateString(),
            ))->all();

        return ['move_ins' => $moveIns, 'move_outs' => $moveOuts, 'renewals' => $renewals];
    }

    private static function row(AccommodationMoveOut $record, string $date): array
    {
        return [
            'id' => $record->id,
            'tenant' => $record->tenant?->display_name ?? $record->tenant_label,
            'property' => $record->property?->address ?: ($record->property_label ?: $record->property?->name),
            'date' => $date,
            'status' => 'Completed',
            'tenant_url' => $record->tenant ? route('portal.accommodation.tenants.show', $record->tenant) : null,
        ];
    }
}
