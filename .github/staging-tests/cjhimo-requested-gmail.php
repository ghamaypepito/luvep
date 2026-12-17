<?php

use App\Http\Controllers\BulkEmailController;
use App\Models\EmailCampaign;
use App\Models\Lead;
use App\Models\MessageTemplate;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

function ensure(bool $ok, string $message): void
{
    if (! $ok) {
        throw new LogicException($message);
    }
}

try {
    $origin = 'https://staging.epathways.co.nz';
    ensure(realpath(getcwd()) === '/var/www/epathways-staging', 'Unexpected deployment directory.');
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    ensure(rtrim(config('app.url'), '/') === $origin && DB::connection()->getDatabaseName() === 'epathways_staging', 'Unexpected application or database.');
    foreach (['QA_JOB' => 'app/Jobs/SendCampaign.php', 'QA_SERVICE' => 'app/Services/CommunicationService.php'] as $expected => $file) {
        ensure(hash_equals((string) getenv($expected), hash_file('sha256', $file)), 'The staging checkout does not match the verified fix.');
    }

    $recipient = 'xyrken@gmail.com';
    $sender = 'eireen@dimmigration.co';
    $display = 'Luv, eP';
    $subject = '[STAGING TEST] Holiday Season – Bulk Mail Reply-To (TKT-CJHIMO)';
    config(['queue.default' => 'sync', 'queue.connections.sync.after_commit' => false]);
    $defaultMailer = Mail::mailer();
    if (! ($defaultMailer->getSymfonyTransport() instanceof EsmtpTransport)) {
        config(['mail.default' => 'smtp']);
    }
    $transport = Mail::mailer()->getSymfonyTransport();
    ensure($transport instanceof EsmtpTransport, 'Staging SMTP transport is unavailable.');
    $host = strtolower($transport->getStream()->getHost());
    ensure($host !== '' && ! in_array($host, ['127.0.0.1', 'localhost', '::1', 'mailpit', 'mailhog'], true),
        'Staging is configured to use a test mail sink instead of external SMTP.');

    Event::listen(MessageSending::class, function (MessageSending $event) use ($recipient, $sender, $display, $subject) {
        $message = $event->message;
        $to = $message->getTo();
        $from = $message->getFrom();
        $reply = $message->getReplyTo();
        ensure(count($to) === 1 && $to[0]->getAddress() === $recipient && ! $message->getCc() && ! $message->getBcc(),
            'The outgoing message has an unexpected recipient.');
        ensure($message->getSubject() === $subject && count($from) === 1 && count($reply) === 1
            && $from[0]->getAddress() === $sender && $from[0]->getName() === $display
            && $reply[0]->getAddress() === $sender && $reply[0]->getName() === $display,
            'The final outgoing email headers did not match the request.');
    });

    $lock = fopen(storage_path('framework/cache/cjhimo-xyrken-single-send.lock'), 'c+');
    ensure(is_resource($lock) && flock($lock, LOCK_EX), 'Cannot acquire the single-send lock.');
    $state = trim(stream_get_contents($lock));
    if ($state === 'accepted') {
        echo "PASS: This exact staging test was already accepted by the mail provider. No duplicate sent.\n";
        exit(0);
    }
    ensure($state === '', 'A previous attempt may have submitted this message. Check Gmail or the provider before retrying.');

    DB::beginTransaction();
    try {
        $actor = User::query()->whereIn('role', ['admin', 'super_admin'])->where('is_active', true)->firstOrFail();
        $lead = Lead::withoutEvents(fn () => Lead::create([
            'first_name' => 'Bulk Mail', 'last_name' => 'Staging Test', 'email' => $recipient, 'stage' => 'Qualified',
        ]));
        $template = MessageTemplate::create([
            'name' => 'CJHIMO staging Gmail header test', 'key' => 'qa-cjhimo-gmail-header-'.bin2hex(random_bytes(6)),
            'department' => '', 'channels' => ['email'], 'is_active' => true,
            'email_subject' => $subject,
            'email_body' => 'This is the requested staging test for TKT-CJHIMO. Open the message details in Gmail to check that Reply-To is Luv, eP <eireen@dimmigration.co>.',
            'from_email' => $sender, 'from_name' => $display,
            'reply_to_email' => $sender, 'reply_to_name' => $display,
        ]);
        $campaignName = 'CJHIMO one-recipient Gmail header test';
        $request = Request::create($origin.'/admin/email/bulk', 'POST', [
            'name' => $campaignName, 'template_id' => $template->id,
            'recipient_lead_ids' => [$lead->id], 'action' => 'send_now',
        ]);
        $request->setUserResolver(fn () => $actor);
        $route = app('router')->getRoutes()->match($request);
        ensure($route->getActionName() === BulkEmailController::class.'@store', 'Unexpected Bulk Mail route.');
        $request->setRouteResolver(fn () => $route);
        $session = app('session')->driver('array');
        $session->start();
        $request->setLaravelSession($session);
        $app->instance('request', $request);
        $app['redirect']->setSession($session);
        auth()->setUser($actor);

        ensure(fwrite($lock, "attempted\n") !== false && fflush($lock), 'Cannot record the send attempt.');
        app(BulkEmailController::class)->store($request);
        $campaign = EmailCampaign::query()->where('name', $campaignName)->where('template_id', $template->id)->sole();
        $log = $campaign->logs()->sole();
        ensure($log->status === 'sent' && $log->sent_at && $log->provider_message_id, 'The external SMTP provider did not confirm acceptance.');
        rewind($lock);
        ensure(ftruncate($lock, 0) && fwrite($lock, "accepted\n") !== false && fflush($lock), 'Cannot persist the acceptance record.');
    } finally {
        DB::rollBack();
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    echo "PASS: Staging SMTP accepted one Bulk Mail message with the requested Gmail recipient and both configured headers.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging send at line '.$error->getLine().': '.
        ($error instanceof LogicException && get_class($error) === LogicException::class ? $error->getMessage() : $error::class)."\n");
    exit(1);
}
