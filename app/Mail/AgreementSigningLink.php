<?php

namespace App\Mail;

use App\Models\AccommodationAgreement;
use App\Models\AccommodationAgreementEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Emails a tenant the link to review and e-sign their Exalt flat/house-sharing
 * agreement. The link carries the agreement's signing token (bearer credential).
 */
class AgreementSigningLink extends Mailable
{
    use Queueable, SerializesModels, TracksAccommodationAgreementEmail;

    public function __construct(
        public string $clientName,
        public string $agreementLabel,
        public string $signUrl,
    ) {}

    protected function canSendTrackedEmail(AccommodationAgreementEmail $event): bool
    {
        $agreement = AccommodationAgreement::find($event->accommodation_agreement_id);
        if (! $agreement?->canSendSigningLinks()) {
            return false;
        }

        // A job queued before a revision must never send its old signing link,
        // or silently give an old recipient a link to the updated agreement.
        $path = parse_url($this->signUrl, PHP_URL_PATH);
        $indexes = $agreement->hasIndividualSigners() ? $agreement->data['signer_indexes'] : [null];
        foreach ($indexes as $index) {
            if ($index !== null && isset($agreement->data['tenant_signatures'][$index])) {
                continue;
            }

            $url = $agreement->signingUrl($index);
            $recipient = $index === null
                ? $agreement->legacySigningRecipient()
                : ($agreement->data['subtenants'][$index]['email'] ?? null);

            if ($url && $recipient && $this->hasTo($recipient) && parse_url($url, PHP_URL_PATH) === $path) {
                $this->signUrl = $url;

                return true;
            }
        }

        return false;
    }

    public function build()
    {
        $sender = AccommodationMailIdentity::address();

        return $this->from($sender->address, $sender->name)
            ->replyTo(AccommodationMailIdentity::replyAddress()->address)
            ->subject('Your Exalt tenancy agreement — ready to sign')
            ->view('emails.agreement-signing-link');
    }
}
