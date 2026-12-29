<?php

namespace Tests\Feature;

use App\Mail\AccommodationSignedCopy;
use App\Mail\AccommodationSigningNotice;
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
    public function only_routine_viewing_messages_copy_staff_automatically(): void
    {
        config(['mail.from.address' => 'support@example.test', 'mail.from.name' => 'Support QA', 'services.contact.reply_to' => 'monitored@example.test']);
        $booking = (new Booking(['service_type' => 'Accommodation Viewing']))->setRelation('property', null);

        foreach ([
            new AccommodationViewingBooked('Test Tenant', 'Test Property', '1 January', '10:00 am'),
            new ViewingConfirmationMail($booking),
        ] as $mail) {
            $envelope = $mail->envelope();
            $this->assertSame('Support QA', $envelope->from->name);
            $this->assertSame('support@example.test', $envelope->from->address);
            $this->assertSame(['monitored@example.test'], array_column($envelope->replyTo, 'address'));
            $this->assertSame(['janille@janilles.me'], array_column($envelope->cc, 'address'));
        }

        $invite = (new OnboardingStageEmail('Pre-tenancy', 'https://example.test/apply/private'))->envelope();
        $this->assertSame('support@example.test', $invite->from->address);
        $this->assertSame(['monitored@example.test'], array_column($invite->replyTo, 'address'));
        $this->assertSame([], $invite->cc);

        $booking->service_type = 'Immigration Consultation';
        $this->assertSame([], (new ViewingConfirmationMail($booking))->envelope()->cc);
    }

    #[Test]
    public function private_signing_messages_have_no_staff_cc_and_the_notice_has_only_a_staff_url(): void
    {
        config(['mail.from.address' => 'support@example.test', 'mail.from.name' => 'Support QA', 'services.contact.reply_to' => 'monitored@example.test']);

        foreach ([
            new AgreementSigningLink('Test Tenant', 'Standard Flatmate', 'https://example.test/agreement/test/sign'),
            new AccommodationSignedCopy('Test Tenant', 'test.pdf'),
        ] as $mail) {
            $mail->build();
            $this->assertTrue($mail->hasFrom('support@example.test', 'Support QA'));
            $this->assertTrue($mail->hasReplyTo('monitored@example.test'));
            $this->assertFalse($mail->hasCc('janille@janilles.me'));
        }

        $notice = (new AccommodationSigningNotice(123))->render();
        $this->assertStringContainsString('/portal/accommodation/forms/agreements', $notice);
        $this->assertStringNotContainsString('/agreement/', $notice);
    }
}
