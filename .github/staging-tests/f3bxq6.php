<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (getenv('QA_PROVIDER_ONLY')) {
    if (realpath(getcwd()) !== '/var/www/epathways-production' || config('app.url') !== 'https://luvep.com') {
        throw new RuntimeException('Unexpected provider-check environment.');
    }
    $key = config('services.brevo.sms_key');
    if (!$key) {
        echo "Production Brevo API key is unavailable.", PHP_EOL;
        exit;
    }
    $reader = Illuminate\Support\Facades\Http::withHeaders(['api-key' => $key])->acceptJson()->timeout(12);
    $account = $reader->get('https://api.brevo.com/v3/account');
    $senders = $reader->get('https://api.brevo.com/v3/senders');
    $domain = $reader->get('https://api.brevo.com/v3/senders/domains/janilles.me');
    $sender = collect($senders->json('senders', []))->first(fn ($s) =>
        strtolower((string) ($s['email'] ?? '')) === 'janille@janilles.me');
    echo json_encode([
        'account_http' => $account->status(),
        'smtp_account_matches' => is_string($account->json('relay.data.userName')) &&
            strcasecmp($account->json('relay.data.userName'), (string) config('mail.mailers.smtp.username')) === 0,
        'senders_http' => $senders->status(),
        'janille_sender_listed' => $senders->successful() ? $sender !== null : null,
        'janille_sender_active' => $sender['active'] ?? null,
        'domain_http' => $domain->status(),
        'janilles_me_authenticated' => $domain->json('authenticated'),
    ], JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}

if (realpath(getcwd()) !== '/var/www/epathways-staging' || config('app.url') !== 'https://staging.epathways.co.nz'
    || app('db')->connection()->getDatabaseName() !== 'epathways_staging'
    || !hash_equals((string) getenv('EXPECTED_SERVICE_HASH'), hash_file('sha256', 'app/Services/CommunicationService.php'))) {
    throw new RuntimeException('Unexpected staging revision.');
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
$checkCaptured = function (string $scenario, bool $exalt = true) use ($transport) {
    $message = $transport->messages()->sole()->getOriginalMessage();
    $from = $message->getFrom()[0];
    $replyTo = $message->getReplyTo()[0] ?? null;
    if ($exalt ? ($from->getAddress() !== 'janille@janilles.me' || $from->getName() !== 'Exalt' || $replyTo?->getAddress() !== 'janille@janilles.me')
        : ($from->getAddress() !== config('mail.from.address') || $replyTo?->getAddress() === 'janille@janilles.me')) {
        throw new RuntimeException('Unexpected captured envelope for '.$scenario);
    }
    echo $scenario.($exalt ? ': Exalt <janille@janilles.me>, Reply-To janille@janilles.me' : ': default sender retained'), PHP_EOL;
    $transport->flush();
};
foreach ([
    'Tenancy signing invitation' => new App\Mail\AgreementSigningLink('QA Tenant', 'Standard Flatmate', $signUrl),
    'Booked viewing notice' => new App\Mail\AccommodationViewingBooked('QA Tenant', 'QA Property', '1 January', '10:00 am'),
    'Viewing confirmation' => new App\Mail\ViewingConfirmationMail($booking),
    'Onboarding notice' => new App\Mail\OnboardingStageEmail('QA pre-tenancy invite', 'Please complete the form.'),
] as $scenario => $mail) {
    $mail->to('capture@example.test')->send($mailer);
    $checkCaptured($scenario);
}

$db = app('db')->connection();
$db->beginTransaction();
try {
    Illuminate\Support\Facades\Mail::fake();
    $service = app(App\Services\CommunicationService::class);
    foreach ([true, false] as $exalt) {
        $service->sendComposedEmail('capture@example.test', 'QA sender verification', 'Synthetic verification',
            accommodation: $exalt ? ['recipient_name' => 'QA Recipient'] : null);
        $mail = Illuminate\Support\Facades\Mail::queued(App\Mail\TemplatedMessage::class)->last();
        $mail->send($mailer);
        $checkCaptured($exalt ? 'Accommodation Compose' : 'Regular Compose', $exalt);
    }
} finally {
    $db->rollBack();
}
