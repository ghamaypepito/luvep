<?php

namespace Tests\Feature;

use App\Mail\AccommodationSignedCopy;
use App\Mail\AccommodationViewingBooked;
use App\Mail\AgreementSigningLink;
use App\Mail\OnboardingStageEmail;
use App\Mail\ViewingConfirmationMail;
use App\Models\Booking;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AccommodationMailIdentityTest extends TestCase
{
    #[Test]
    public function viewing_and_onboarding_messages_use_the_exalt_mailbox(): void
    {
        $booking = (new Booking)->setRelation('property', null);

        foreach ([
            new AccommodationViewingBooked('Test Tenant', 'Test Property', '1 January', '10:00 am'),
            new ViewingConfirmationMail($booking),
            new OnboardingStageEmail('Pre-tenancy form', 'Please complete the form.'),
        ] as $mail) {
            $envelope = $mail->envelope();
            $this->assertSame('Exalt', $envelope->from->name);
            $this->assertSame('janille@janilles.me', $envelope->from->address);
            $this->assertSame(['janille@janilles.me'], array_column($envelope->replyTo, 'address'));
        }
    }

    #[Test]
    public function signing_invitations_and_completed_copies_use_the_configured_exalt_mailbox(): void
    {
        config(['accommodation.mail.address' => 'exalt@example.test', 'accommodation.mail.name' => 'Exalt QA']);

        foreach ([
            new AgreementSigningLink('Test Tenant', 'Standard Flatmate', 'https://example.test/agreement/test/sign'),
            new AccommodationSignedCopy('Test Tenant', 'test.pdf'),
        ] as $mail) {
            $mail->build();
            $this->assertTrue($mail->hasFrom('exalt@example.test', 'Exalt QA'));
            $this->assertTrue($mail->hasReplyTo('exalt@example.test', 'Exalt QA'));
        }
    }
}
