<?php

use App\Http\Controllers\ComposeController;
use App\Models\EmailBranding;
use App\Models\MessageLog;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\CommunicationService;
use App\Services\EmailFooterComposer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$run = getenv('QA_RUN');
$origin = 'https://staging.epathways.co.nz';
check(rtrim(config('app.url'), '/') === $origin && DB::connection()->getDatabaseName() === 'epathways_staging', 'Not staging.');
check((bool) preg_match('/^\d+-\d+$/D', $run ?: ''), 'Invalid run ID.');
foreach ([
    'QA_CONTROLLER' => 'app/Http/Controllers/ComposeController.php',
    'QA_SENDER' => 'app/Services/CommunicationService.php',
    'QA_LISTENER' => 'app/Listeners/MarkMessageLogSent.php',
    'QA_VIEW' => 'resources/js/components/email/ComposeView.jsx',
] as $env => $file) {
    check(hash_equals((string) getenv($env), hash_file('sha256', $file)), 'Unexpected deployed revision.');
}

$email = "education-compose-{$run}@example.test";
$recipient = "school-{$run}@example.test";
$copy = "copy-{$run}@example.test";
$templateName = "January trip email to schools — staging QA {$run}";
$subject = 'An Opportunity for Your Students | January 2027';
$body = '<p>Dear School Team,</p><p>This synthetic staging email verifies the Education banner and consultation CTA in Compose.</p>';
$path = '/portal/education/compose/send';
$art = [
    "email-branding/qa-bsk9et-{$run}-banner.png" => 'https://luvep.com/storage/email-branding/9aS33aWQpPIefks0repYxE99zwE5lzAUYkzXDmX2.png',
    "email-branding/qa-bsk9et-{$run}-cta.jpg" => 'https://luvep.com/storage/email-branding/3t8P4XW8L0qSgutD0UCA9NMi2au6VUeYA98Bee2u.jpg',
];
[$bannerPath, $ctaPath] = array_keys($art);
$disk = Storage::disk('public');

try {
    switch (getenv('QA_MODE')) {
        case 'setup':
            foreach ($art as $fixturePath => $publicUrl) {
                $image = Http::timeout(15)->get($publicUrl)->throw()->body();
                check(getimagesizefromstring($image) !== false && $disk->put($fixturePath, $image), 'Cannot stage the Education artwork.');
            }
            $password = Str::random(48);
            $user = User::withoutEvents(fn () => User::create([
                'name' => 'Education Staging QA', 'email' => $email, 'password' => $password,
                'role' => 'education', 'is_active' => true,
            ]));
            $template = MessageTemplate::create([
                'name' => $templateName, 'department' => 'education', 'channels' => ['email'],
                'email_subject' => $subject, 'email_body' => $body, 'branding' => 'education', 'is_active' => true,
                'banner_image' => $bannerPath, 'footer_image' => $ctaPath,
            ]);
            $result = ['template' => $template->id] + compact('email', 'password', 'recipient', 'copy', 'subject', 'origin');
            break;

        case 'mail':
            $user = User::where('email', $email)->sole();
            $template = MessageTemplate::where('name', $templateName)->sole();
            $withCopy = getenv('QA_COPY') === '1';
            $payload = [
                'emails' => [$recipient], 'template_id' => $template->id, 'subject' => $subject, 'body' => $body,
            ] + ($withCopy ? ['cc' => [$copy]] : []);

            // The deployed controller runs as Education. Mail and queue overrides only affect this CLI process.
            config(['mail.default' => 'array', 'queue.default' => 'sync']);
            Mail::purge('array');
            $transport = Mail::mailer('array')->getSymfonyTransport();
            auth()->setUser($user);
            $request = Request::create($origin.$path, 'POST', $payload);
            $request->setUserResolver(fn () => $user);
            $matchedRoute = app('router')->getRoutes()->match($request);
            check($matchedRoute->getName() === 'portal.education.compose.send', 'Unexpected controller route.');
            $request->setRouteResolver(fn () => $matchedRoute);
            $session = app('session')->driver('array');
            $session->start();
            $request->setLaravelSession($session);
            $app->instance('request', $request);
            $app['redirect']->setSession($session);
            $response = app(ComposeController::class)->send($request, app(CommunicationService::class));
            check($response->getSession()->get('success') === 'Email submitted for delivery to 1 recipient.', 'Compose rejected submission.');
            check($transport->messages()->count() === 1, 'Expected one transported message.');

            $sent = $transport->messages()->first();
            $msg = $sent->getOriginalMessage();
            $addresses = fn ($items) => array_map(fn ($address) => $address->getAddress(), $items);
            $to = $addresses($msg->getTo());
            $cc = $addresses($msg->getCc());
            $html = $msg->getHtmlBody();
            check($to === [$recipient] && $cc === ($withCopy ? [$copy] : []), 'Mail envelope mismatch.');
            check($msg->getSubject() === $subject, 'Subject mismatch.');
            $brand = EmailBranding::resolveAssets('education');
            $cta = app(EmailFooterComposer::class)->composeUrl(
                $disk->path($ctaPath), 'BOOK NOW', $brand['callNumber'] ? 'CALL '.$brand['callNumber'] : null, EmailBranding::accentFor('education')
            );
            check($cta && $disk->exists($bannerPath), 'Education artwork unavailable.');
            check(str_contains($html, e($disk->url($bannerPath))) && str_contains($html, e($cta)), 'Education banner or CTA missing.');
            $id = (int) $msg->getHeaders()->get('X-Log-Id')->getBodyAsString();
            $log = MessageLog::findOrFail($id);
            check($log->status === MessageLog::STATUS_SENT && $log->sent_at && $log->provider_message_id === $sent->getMessageId(),
                'Mail transport acceptance was not recorded.');
            $result = compact('html', 'subject', 'to', 'cc');
            break;

        case 'cleanup':
            $disk->delete(array_keys($art));
            MessageLog::where('source', 'compose')->where('recipient_address', $recipient)->where('subject', $subject)->delete();
            MessageTemplate::where('name', $templateName)->where('department', 'education')->delete();
            User::where('email', $email)->where('role', 'education')
                ->update(['is_active' => false, 'password' => bcrypt(Str::random(48)), 'remember_token' => null]);
            $result = [];
            break;

        default:
            throw new RuntimeException('Unknown QA mode.');
    }

    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging Compose '.getenv('QA_MODE').' failed at line '.$error->getLine().': '.get_class($error)."\n");
    exit(1);
}
