<?php

namespace App\Listeners;

use App\Models\AccommodationEmailMessage;
use App\Services\Accommodation\RecordCommunications;
use Illuminate\Mail\Events\{MessageSending, MessageSent};
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Throwable;

class TrackAccommodationEmail
{
    public function prepare(MessageSending $event): void
    {
        $mail = $event->message;
        $headers = $mail->getHeaders();
        $context = $headers->get(RecordCommunications::HEADER);
        if (! $context) {
            return;
        }

        $headers->remove(RecordCommunications::HEADER);
        if (count($mail->getTo()) !== 1 || ! preg_match('/^([a-z-]+):(\d+)$/D', $context->getBodyAsString(), $parts)) {
            return;
        }

        $id = Str::uuid().'@accommodation.luvep.com';
        try {
            AccommodationEmailMessage::create([
                'direction' => 'out', 'message_id' => $id,
                'record_type' => (int) $parts[2] ? $parts[1] : null,
                'record_id' => (int) $parts[2] ?: null,
                'address' => strtolower($mail->getTo()[0]->getAddress()),
                'subject' => Str::limit((string) $mail->getSubject(), 255, ''),
            ]);
            $headers->remove('Message-ID');
            $headers->addIdHeader('Message-ID', $id);
        } catch (Throwable $error) {
            Log::warning('Accommodation email tracking could not start', ['error_type' => $error::class]);
        }
    }

    public function sent(MessageSent $event): void
    {
        $mail = $event->sent->getOriginalMessage();
        $id = $mail instanceof Email ? $mail->getHeaders()->get('Message-ID')?->getBodyAsString() : null;
        $id = trim((string) $id, '<> ');
        if (! str_ends_with($id, '@accommodation.luvep.com')) {
            return;
        }

        try {
            AccommodationEmailMessage::where('direction', 'out')->where('message_id', $id)->update([
                'occurred_at' => now(),
                'provider_message_id' => Str::limit(trim($event->sent->getMessageId(), '<> '), 255, ''),
            ]);
        } catch (Throwable $error) {
            Log::warning('Accommodation email tracking could not record delivery', ['error_type' => $error::class]);
        }
    }
}
