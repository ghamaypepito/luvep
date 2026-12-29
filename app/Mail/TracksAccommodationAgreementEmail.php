<?php

namespace App\Mail;

use App\Models\AccommodationAgreementEmail;
use Illuminate\Support\Facades\DB;

trait TracksAccommodationAgreementEmail
{
    public ?int $agreementEmailId = null;
    public ?array $accommodationRecord = null;

    public function headers(): \Illuminate\Mail\Mailables\Headers
    {
        return \App\Services\Accommodation\RecordCommunications::headers($this->accommodationRecord ?? null);
    }

    public function send($mailer)
    {
        if ($this->agreementEmailId === null) {
            return parent::send($mailer);
        }

        return DB::transaction(function () use ($mailer) {
            $event = AccommodationAgreementEmail::whereKey($this->agreementEmailId)->lockForUpdate()->first();
            if (! $event || in_array($event->status, ['sent', 'superseded'], true)) {
                return null;
            }

            if (! $this->canSendTrackedEmail($event)) {
                $event->update(['status' => 'superseded']);

                return null;
            }

            $sent = parent::send($mailer);
            $event->update($sent
                ? ['status' => 'sent', 'sent_at' => now(), 'transport_message_id' => $sent->getMessageId()]
                : ['status' => 'failed']);

            return $sent;
        });
    }

    protected function canSendTrackedEmail(AccommodationAgreementEmail $event): bool
    {
        return true;
    }

    public function failed($error): void
    {
        if ($this->agreementEmailId !== null) {
            AccommodationAgreementEmail::whereKey($this->agreementEmailId)
                ->whereNotIn('status', ['sent', 'superseded'])->update(['status' => 'failed']);
        }
    }
}
