<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (getenv('QA_PROVIDER_ONLY')) {
    $key = config('services.brevo.sms_key');
    if (!$key) {
        echo "Production Brevo API key is unavailable.", PHP_EOL;
        exit;
    }
    $reader = Illuminate\Support\Facades\Http::withHeaders(['api-key' => $key])->acceptJson()->timeout(12);
    $account = $reader->get('https://api.brevo.com/v3/account');
    $senders = $reader->get('https://api.brevo.com/v3/senders/list');
    $domains = $reader->get('https://api.brevo.com/v3/senders/domains');
    echo json_encode([
        'account_http' => $account->status(),
        'smtp_account_matches' => is_string($account->json('relay.data.userName')) &&
            strcasecmp($account->json('relay.data.userName'), (string) config('mail.mailers.smtp.username')) === 0,
        'email_plans' => collect($account->json('plan', []))->filter(fn ($p) => ($p['type'] ?? null) !== 'sms')
            ->map(fn ($p) => Illuminate\Support\Arr::only($p, ['type', 'credits', 'creditsType']))->values(),
        'senders_http' => $senders->status(),
        'janille_sender_active' => collect($senders->json('senders', []))->first(fn ($s) =>
            strtolower((string) ($s['email'] ?? '')) === 'janille@janilles.me')['active'] ?? null,
        'domains_http' => $domains->status(),
        'janilles_me_authenticated' => collect($domains->json('domains', []))->first(fn ($d) =>
            strtolower((string) ($d['domain_name'] ?? '')) === 'janilles.me')['authenticated'] ?? null,
    ], JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}

if (!hash_equals((string) getenv('EXPECTED_IDENTITY_HASH'), hash_file('sha256', 'app/Mail/AccommodationMailIdentity.php'))) {
    throw new RuntimeException('Unexpected staging revision.');
}

$mailer = app('mail.manager')->mailer('array');
$transport = $mailer->getSymfonyTransport();
$booking = (new App\Models\Booking)->setRelation('property', null);
foreach ([
    new App\Mail\AgreementSigningLink('QA Tenant', 'Standard Flatmate', 'https://example.test/agreement/qa/sign'),
    new App\Mail\AccommodationViewingBooked('QA Tenant', 'QA Property', '1 January', '10:00 am'),
    new App\Mail\ViewingConfirmationMail($booking),
    new App\Mail\OnboardingStageEmail('QA pre-tenancy invite', 'Please complete the form.'),
] as $mail) {
    $mail->to('capture@example.test')->send($mailer);
    $message = $transport->messages()->sole()->getOriginalMessage();
    $from = $message->getFrom()[0];
    $replyTo = $message->getReplyTo()[0];
    if ($from->getAddress() !== 'janille@janilles.me' || $from->getName() !== 'Exalt' || $replyTo->getAddress() !== 'janille@janilles.me') {
        throw new RuntimeException('Unexpected captured envelope for '.get_class($mail));
    }
    echo get_class($mail).': Exalt <janille@janilles.me>, Reply-To janille@janilles.me', PHP_EOL;
    $transport->flush();
}
