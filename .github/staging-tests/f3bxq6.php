<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (realpath(getcwd()) !== '/var/www/epathways-staging' || config('app.url') !== 'https://staging.epathways.co.nz'
    || app('db')->connection()->getDatabaseName() !== 'epathways_staging'
    || !hash_equals((string) getenv('EXPECTED_SERVICE_HASH'), hash_file('sha256', 'app/Services/CommunicationService.php'))) {
    throw new RuntimeException('Unexpected staging revision.');
}

$support = 'support@luvep.com';
$staff = 'janille@janilles.me';
$monitored = config('services.contact.reply_to');
if (config('mail.from.address') !== $support || ! $monitored) {
    echo 'Using process-local Support routing for the capture because staging uses different mailbox settings.', PHP_EOL;
    $monitored = $monitored ?: 'monitored@example.test';
    config(['mail.from.address' => $support, 'services.contact.reply_to' => $monitored]);
}
$mailer = app('mail.manager')->mailer('array');
$transport = $mailer->getSymfonyTransport();
$booking = (new App\Models\Booking)->setRelation('property', null);
$agreement = new App\Models\AccommodationAgreement;
$agreement->signing_token = Illuminate\Support\Str::random(40);
$signUrl = $agreement->signingUrl();
if (parse_url($signUrl, PHP_URL_HOST) !== 'staging.epathways.co.nz') {
    throw new RuntimeException('Signing link is outside staging.');
}
$checkCaptured = function (string $scenario, bool $copied, bool $notice = false) use ($transport, $support, $monitored, $staff) {
    $message = $transport->messages()->sole()->getOriginalMessage();
    $from = $message->getFrom()[0];
    $replyTo = $message->getReplyTo()[0] ?? null;
    $cc = array_map(fn ($address) => $address->getAddress(), $message->getCc());
    if ($from->getAddress() !== $support || $replyTo?->getAddress() !== $monitored || $cc !== ($copied ? [$staff] : [])) {
        throw new RuntimeException('Unexpected captured envelope for '.$scenario);
    }
    if ($notice && ($message->getTo()[0]->getAddress() !== $staff || str_contains((string) $message->getTextBody(), '/agreement/')) ) {
        throw new RuntimeException('Unexpected recipient or private signing URL in staff notice.');
    }
    echo $scenario.': Support From, monitored Reply-To, '.($copied ? 'Janille CC' : 'no Janille CC'), PHP_EOL;
    $transport->flush();
};
foreach ([
    'Booked viewing notice' => new App\Mail\AccommodationViewingBooked('QA Tenant', 'QA Property', '1 January', '10:00 am'),
    'Viewing confirmation' => new App\Mail\ViewingConfirmationMail($booking),
    'Onboarding notice' => new App\Mail\OnboardingStageEmail('QA pre-tenancy invite', 'Please complete the form.'),
] as $scenario => $mail) {
    $mail->to('capture@example.test')->send($mailer);
    $checkCaptured($scenario, true);
}
$signing = new App\Mail\AgreementSigningLink('QA Tenant', 'Standard Flatmate', $signUrl);
$signing->to('capture@example.test')->send($mailer);
$checkCaptured('Tenancy signing invitation with a staging URL', false);
$notice = new App\Mail\AccommodationSigningNotice(123);
$notice->to($staff)->send($mailer);
$checkCaptured('Separate notice to Janille with staff URL only', false, true);

$db = app('db')->connection();
$db->beginTransaction();
try {
    Illuminate\Support\Facades\Mail::fake();
    $service = app(App\Services\CommunicationService::class);
    foreach (['Accommodation Compose' => [], 'Private Accommodation Compose' => ['auto_staff_copy' => false], 'Regular Compose' => null] as $scenario => $accommodation) {
        $service->sendComposedEmail('capture@example.test', 'QA sender verification', 'Synthetic verification',
            accommodation: $accommodation);
        $mail = Illuminate\Support\Facades\Mail::queued(App\Mail\TemplatedMessage::class)->last();
        $mail->send($mailer);
        $checkCaptured($scenario, $scenario === 'Accommodation Compose');
    }
} finally {
    $db->rollBack();
}
