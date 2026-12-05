<?php

namespace App\Services\Reports;

use App\Models\LeadNote;
use App\Models\User;
use Carbon\CarbonImmutable;

final class ImmigrationLeadFollowUps
{
    public const DAYS = [1, 4, 7];

    public const CHANNELS = [
        'email' => 'Email',
        'whatsapp' => 'WhatsApp',
        'phone' => 'Phone call',
        'other' => 'Other',
    ];

    public const ACTIVITIES = [
        'contacted' => 'Initial contact',
        'follow_up' => 'Follow-up made',
        'response' => 'Response received',
    ];

    public static function forPeriod(User $user, string $from, string $to): array
    {
        $entries = LeadNote::query()
            ->where('user_id', $user->id)
            ->where('follow_up_on', '>=', $from)
            ->where('follow_up_on', '<', CarbonImmutable::parse($to)->addDay()->toDateString())
            ->with(['lead' => fn ($query) => $query->inLeadPipeline()->select('id', 'first_name', 'last_name', 'status')])
            ->orderByDesc('follow_up_on')
            ->orderByDesc('id')
            ->get();

        return [
            'leadsContacted' => $entries->whereIn('follow_up_activity', ['contacted', 'follow_up'])->unique('lead_id')->count(),
            'followUpsMade' => $entries->where('follow_up_activity', 'follow_up')->count(),
            'responsesReceived' => $entries->where('follow_up_activity', 'response')->count(),
            'entries' => $entries->map(fn (LeadNote $note) => [
                'id' => $note->id,
                'leadId' => $note->lead?->id,
                'leadName' => $note->lead ? (trim($note->lead->first_name.' '.$note->lead->last_name) ?: 'Lead #'.$note->lead_id) : 'Lead #'.$note->lead_id,
                'status' => $note->lead ? ($note->lead->status ?: 'Unassigned') : 'Outside lead pipeline',
                'date' => $note->follow_up_on->toDateString(),
                'day' => $note->follow_up_day,
                'channel' => self::CHANNELS[$note->follow_up_channel],
                'activity' => self::ACTIVITIES[$note->follow_up_activity],
                'details' => $note->body,
            ])->values(),
        ];
    }
}
