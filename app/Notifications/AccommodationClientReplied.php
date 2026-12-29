<?php

namespace App\Notifications;

use App\Models\AccommodationEmailMessage;
use Illuminate\Notifications\Notification;

class AccommodationClientReplied extends Notification
{
    public function __construct(private readonly AccommodationEmailMessage $message) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'Accommodation client replied',
            'body' => 'An email reply was linked to an Accommodation record.',
            'link' => route('portal.accommodation.communications.show', [
                $this->message->record_type, $this->message->record_id,
            ], false),
        ];
    }
}
