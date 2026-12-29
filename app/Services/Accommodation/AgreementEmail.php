<?php

namespace App\Services\Accommodation;

use App\Mail\AccommodationMailIdentity;
use App\Mail\AccommodationSignedCopy;
use App\Mail\AccommodationSigningNotice;
use App\Mail\AgreementSigningLink;
use App\Models\AccommodationAgreement;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Throwable;

class AgreementEmail
{
    public function signingDeliveryError(): ?string
    {
        return app(AgreementMailAvailability::class)->isOutOfCredits()
            ? 'Signing email was not sent because the mail provider has no email credits. Use Resend signing emails once sending capacity is restored.'
            : null;
    }

    public static function exaltAddress(): ?string
    {
        $address = config('mail.accommodation_signed_copy_to');

        return filter_var((string) $address, FILTER_VALIDATE_EMAIL) ? $address : null;
    }

    public function signingLink(AccommodationAgreement $agreement, string $recipient, ?int $index = null): bool
    {
        $queued = $this->queueSigningLink($agreement, $recipient, $index);
        if ($queued) {
            $this->notifySigning($agreement->id);
        }

        return $queued;
    }

    private function queueSigningLink(AccommodationAgreement $agreement, string $recipient, ?int $index = null): bool
    {
        $url = $agreement->signingUrl($index);
        if (! $url || ! filter_var($recipient, FILTER_VALIDATE_EMAIL) || $this->signingDeliveryError()) {
            return false;
        }

        $person = $index === null ? null : $agreement->data['subtenants'][$index];
        $name = $person ? trim($person['first_name'].' '.($person['last_name'] ?? '')) : $agreement->client_name;

        return $this->queue($agreement, 'signing_link', $recipient, new AgreementSigningLink(
            $name ?: 'there', $agreement->typeLabel(), $url
        ));
    }

    public function signingLinks(AccommodationAgreement $agreement): bool
    {
        $queued = true;
        $pending = false;
        $anyQueued = false;
        foreach ($agreement->data['signer_indexes'] as $index) {
            if (isset($agreement->data['tenant_signatures'][$index])) {
                continue;
            }
            $pending = true;
            $signerQueued = $this->queueSigningLink($agreement, $agreement->data['subtenants'][$index]['email'] ?? '', $index);
            $anyQueued = $anyQueued || $signerQueued;
            $queued = $queued && $signerQueued;
        }
        if ($anyQueued) {
            $this->notifySigning($agreement->id);
        }

        return $pending && $queued;
    }

    public function notifySigning(int $agreementId): void
    {
        try {
            Mail::to(AccommodationMailIdentity::staffCopy())->queue(new AccommodationSigningNotice($agreementId));
        } catch (Throwable) {
            Log::warning('Accommodation signing staff notice could not be queued', ['agreement' => $agreementId]);
        }
    }

    public function completedCopy(AccommodationAgreement $agreement, bool $exalt = false): bool
    {
        $recipient = $exalt ? self::exaltAddress() : data_get($agreement->data, 'recipient_email');
        if (! filter_var((string) $recipient, FILTER_VALIDATE_EMAIL)
            || ! $agreement->signed_pdf_path || ! Storage::disk('local')->exists($agreement->signed_pdf_path)) {
            return false;
        }

        return $this->queue($agreement, $exalt ? 'exalt_copy' : 'client_copy', $recipient,
            new AccommodationSignedCopy($agreement->client_name, $agreement->signed_pdf_path, forExalt: $exalt));
    }

    private function queue(AccommodationAgreement $agreement, string $kind, string $recipient, AgreementSigningLink|AccommodationSignedCopy $mail): bool
    {
        try {
            $event = $agreement->emails()->create(['kind' => $kind]);
            $mail->agreementEmailId = $event->id;
            if ($kind !== 'exalt_copy') {
                $mail->accommodationRecord = match (true) {
                    (bool) $agreement->tenant_id => ['type' => 'tenant', 'id' => $agreement->tenant_id],
                    (bool) $agreement->eoi_submission_id => ['type' => 'enquiry', 'id' => $agreement->eoi_submission_id],
                    default => ['type' => 'review', 'id' => 0],
                };
            }
            Mail::to($recipient)->queue($mail);

            return true;
        } catch (Throwable $error) {
            if (isset($event)) {
                $mail->failed($error);
            }
            Log::error('Agreement email could not be queued', ['agreement' => $agreement->id, 'kind' => $kind, 'error' => $error->getMessage()]);

            return false;
        }
    }
}
