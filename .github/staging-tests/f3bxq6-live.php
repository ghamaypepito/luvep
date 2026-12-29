<?php

use App\Http\Controllers\Portal\Accommodation\ExaltEmailController;
use App\Mail\{AccommodationSigningNotice, AccommodationViewingBooked, OnboardingStageEmail, TemplatedMessage, ViewingConfirmationMail};
use App\Models\{AccommodationAgreement, Booking, MessageTemplate, User};
use App\Services\Accommodation\{ExaltEmailActions, ExaltEmailTemplates};
use App\Services\CommunicationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, Mail};
use Illuminate\Support\Str;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = app('db')->connection();
if (realpath(getcwd()) !== '/var/www/epathways-production' || config('app.url') !== 'https://luvep.com'
    || $db->getDatabaseName() !== 'epathways_production'
    || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Http/Controllers/Portal/Accommodation/ExaltEmailController.php'))) {
    throw new RuntimeException('Unexpected production revision or environment.');
}

$support = 'support@luvep.com';
$staffCopy = 'janille@janilles.me';
$monitored = config('services.contact.reply_to');
if (config('mail.from.address') !== $support || ! filled($monitored) || ! filled(config('services.imap.password'))
    || strcasecmp($monitored, (string) config('services.imap.username')) !== 0) {
    throw new RuntimeException('Production Support or monitored Reply-To configuration did not match.');
}
$recipient = 'qa-accommodation-'.Str::lower(Str::random(10)).'@example.test';
$mailer = app('mail.manager')->mailer('array');
$transport = $mailer->getSymfonyTransport();
Mail::fake();

$capture = function (string $label, $mailable, string $to, array $copies, string $expectedUrl = '', bool $staffNotice = false) use ($mailer, $transport, $support, $monitored) {
    $mailable->send($mailer);
    $message = $transport->messages()->sole()->getOriginalMessage();
    $addresses = fn ($addresses) => array_map(fn ($address) => $address->getAddress(), $addresses);
    $body = ($message->getHtmlBody() ?? '').($message->getTextBody() ?? '');
    if ($addresses($message->getFrom()) !== [$support] || $addresses($message->getReplyTo()) !== [$monitored]
        || $addresses($message->getTo()) !== [$to] || $addresses($message->getCc()) !== $copies
        || ($expectedUrl !== '' && ! str_contains($body, $expectedUrl))
        || ($staffNotice && (str_contains($body, '/agreement/') || $message->getAttachments() !== []))) {
        throw new RuntimeException('Incorrect live mail headers or content for '.$label);
    }
    $transport->flush();
    echo $label.': Support From and monitored Reply-To, '.($copies ? 'Janille CC' : 'no CC').PHP_EOL;
};

$booking = (new Booking(['service_type' => 'Accommodation Viewing']))->setRelation('property', null);
$capture('Viewing confirmation', (new ViewingConfirmationMail($booking))->to($recipient), $recipient, [$staffCopy]);
$capture('Booked viewing notice', (new AccommodationViewingBooked('QA Tenant', 'QA Property', '1 January', '10:00 am'))->to($recipient), $recipient, [$staffCopy]);
$capture('Onboarding notice with a client action', (new OnboardingStageEmail('QA pre-tenancy invite', 'Please complete your form.'))->to($recipient), $recipient, []);

$db->beginTransaction();
try {
    $staff = new User(['name' => 'Accommodation Mail QA', 'role' => User::ROLE_ADMIN, 'is_active' => true]);
    Auth::setUser($staff);
    $templates = app(ExaltEmailTemplates::class);
    $service = app(CommunicationService::class);
    $send = function (string $key, ?int $agreementId = null) use ($staff, $templates, $service, $recipient) {
        $template = MessageTemplate::active()->forDepartment('accommodation')->where('key', $key)->sole();
        $fields = collect($templates->metadata($template)['fields'])->mapWithKeys(fn ($field) => [$field['key'] => 'QA sample'])->all();
        $request = Request::create('/portal/accommodation/compose/exalt-template/send', 'POST', [
            'template_id' => $template->id, 'email' => $recipient, 'action_id' => $agreementId, 'fields' => $fields,
        ]);
        $request->setUserResolver(fn () => $staff);
        app()->instance('request', $request);
        app(ExaltEmailController::class)->send($request, $templates, app(ExaltEmailActions::class), $service);
    };

    $send('exalt_client_01');
    $capture('Routine Exalt acknowledgement from Compose', Mail::queued(TemplatedMessage::class)->sole(), $recipient, [$staffCopy]);
    $agreement = AccommodationAgreement::withoutEvents(fn () => AccommodationAgreement::create([
        'agreement_type' => 'standard_flatmate', 'client_name' => 'QA Tenant', 'property_address' => 'QA only',
        'status' => AccommodationAgreement::STATUS_SENT, 'signing_token' => Str::random(48), 'data' => ['recipient_email' => $recipient],
    ]));
    $send('exalt_client_05', $agreement->id);
    $invitation = Mail::queued(TemplatedMessage::class)->last();
    $capture('Client signing invitation with production link', $invitation, $recipient, [], $agreement->signingUrl());
    $notice = Mail::queued(AccommodationSigningNotice::class)->sole();
    if ($notice->agreementId !== $agreement->id) throw new RuntimeException('Staff notice was linked to the wrong agreement.');
    $capture('Separate notice to Janille', $notice, $staffCopy, [], 'https://luvep.com/portal/accommodation/forms/agreements', true);

    $service->sendComposedEmail($recipient, 'QA ordinary Compose', 'Sample');
    $capture('Regular Compose', Mail::queued(TemplatedMessage::class)->last(), $recipient, []);
} finally {
    $db->rollBack();
}
echo "Synthetic records rolled back. No email delivered externally.\n";
