<?php

namespace App\Services\Accommodation;

use App\Models\{AccommodationEmailMessage, AccommodationHomeEnquiry, AccommodationViewingAttendee, Booking, EoiSubmission, Tenant, User};
use App\Notifications\AccommodationClientReplied;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RecordCommunications
{
    public const HEADER = 'X-Luvep-Accommodation-Record';

    public const TYPES = [
        'enquiry' => EoiSubmission::class,
        'home-enquiry' => AccommodationHomeEnquiry::class,
        'viewing' => Booking::class,
        'attendee' => AccommodationViewingAttendee::class,
        'tenant' => Tenant::class,
    ];

    public function record(string $type, int $id): ?Model
    {
        $class = self::TYPES[$type] ?? null;
        if (! $class) {
            return null;
        }

        $record = $class::find($id);

        return $record instanceof Booking && $record->service_type !== 'Accommodation Viewing' ? null : $record;
    }

    public static function headers(?array $context): Headers
    {
        return new Headers(text: $context ? [self::HEADER => $context['type'].':'.$context['id']] : []);
    }

    public function references(string $inReplyTo, string $references): array
    {
        preg_match_all('/<([^<>\s]+)>|([^\s<>,]+)/', $inReplyTo.' '.$references, $matches, PREG_SET_ORDER);
        return collect($matches)->map(fn ($match) => $match[1] ?: ($match[2] ?? ''))
            ->filter(fn ($id) => str_contains($id, '@') && strlen($id) <= 255)->unique()->take(50)->values()->all();
    }

    public function isAccommodationReply(array $references): bool
    {
        return $references !== [] && $this->outbound($references)->exists();
    }

    public function receive(string $id, string $sender, array $references, ?string $subject, string $body, DateTimeInterface $at): bool
    {
        $id = trim($id, '<> ');
        $sender = strtolower(trim($sender));
        if (! $id || strlen($id) > 255 || ! filter_var($sender, FILTER_VALIDATE_EMAIL) || ! $this->isAccommodationReply($references)) {
            return false;
        }

        return DB::transaction(function () use ($id, $sender, $references, $subject, $body, $at) {
            $outbound = $this->outbound($references)->get();
            $targets = $outbound->filter(fn ($row) => $row->record_id && $row->address === $sender)
                ->unique(fn ($row) => $row->record_type.':'.$row->record_id);
            $target = $targets->count() === 1 ? $targets->first() : null;
            $record = $target ? $this->record($target->record_type, $target->record_id) : null;
            $matches = $record && strcasecmp(trim((string) $record->email), $sender) === 0
                && $outbound->every(fn ($row) => $row->record_type === $target->record_type && $row->record_id === $target->record_id);
            $reply = AccommodationEmailMessage::query()->firstOrCreate(['direction' => 'in', 'message_id' => $id], [
                'record_type' => $matches ? $target->record_type : null,
                'record_id' => $matches ? $target->record_id : null,
                'address' => $sender, 'subject' => Str::limit((string) $subject, 255, ''),
                'body' => Str::limit($body, 30000, ''), 'occurred_at' => $at,
                'review_reason' => $matches ? null : 'Check the original thread and sender before linking.',
            ]);
            if ($reply->wasRecentlyCreated && $matches) {
                $this->notify($reply);
            }

            return $reply->wasRecentlyCreated;
        });
    }

    public function assign(int $messageId, string $type, int $recordId, User $staff): void
    {
        DB::transaction(function () use ($messageId, $type, $recordId, $staff) {
            $reply = AccommodationEmailMessage::where('direction', 'in')->whereNull('record_id')->lockForUpdate()->findOrFail($messageId);
            $record = $this->record($type, $recordId);
            if (! $record || strcasecmp(trim((string) $record->email), $reply->address) !== 0) {
                throw \Illuminate\Validation\ValidationException::withMessages(['record_id' => 'Select the verified record with the same email address.']);
            }
            $reply->update(['record_type' => $type, 'record_id' => $recordId, 'reviewed_by' => $staff->id, 'review_reason' => null]);
            $this->notify($reply);
        });
    }

    private function outbound(array $references): \Illuminate\Database\Eloquent\Builder
    {
        return AccommodationEmailMessage::where('direction', 'out')->whereNotNull('occurred_at')
            ->where(fn ($query) => $query->whereIn('message_id', $references)->orWhereIn('provider_message_id', $references));
    }

    private function notify(AccommodationEmailMessage $reply): void
    {
        $address = strtolower((string) config('accommodation_onboarding.owners.Janille'));
        if ($address === '') {
            return;
        }
        $janille = User::whereRaw('LOWER(email) = ?', [$address])->where('is_active', true)->first();
        if ($janille && ViewingSchedule::staffCanManage($janille)) {
            $janille->notify(new AccommodationClientReplied($reply));
        }
    }
}
