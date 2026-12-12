<?php

use App\Http\Controllers\ComposeController;
use App\Models\MessageLog;
use App\Models\User;
use App\Services\CommunicationService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function expect(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

expect(realpath(getcwd()) === '/var/www/epathways-staging'
    && rtrim((string) config('app.url'), '/') === 'https://staging.epathways.co.nz'
    && DB::connection()->getDatabaseName() === 'epathways_staging', 'Staging isolation check failed');

$recipients = json_decode((string) getenv('COMPOSE_QA_RECIPIENTS'), true, flags: JSON_THROW_ON_ERROR);
$to = strtolower($recipients['to']);
$cc = strtolower($recipients['cc']);
expect($to !== $cc && filter_var($to, FILTER_VALIDATE_EMAIL) && filter_var($cc, FILTER_VALIDATE_EMAIL)
    && str_ends_with($to, '@gmail.com') && str_ends_with($cc, '@gmail.com'), 'Invalid test inboxes');

$mailer = config('mail.mailers.'.config('mail.default'), []);
$smtpHost = strtolower((string) (parse_url((string) ($mailer['url'] ?? ''), PHP_URL_HOST) ?: ($mailer['host'] ?? '')));
expect(($mailer['transport'] ?? null) === 'smtp' && ! in_array($smtpHost, ['', 'localhost', '127.0.0.1', '::1'], true),
    'Staging external SMTP is not configured');
config(['queue.default' => 'sync', 'queue.connections.sync.after_commit' => false]);

function compose(string $portal, User $staff, bool $send, array $payload = []): Request
{
    $name = "portal.{$portal}.compose".($send ? '.send' : '');
    $route = app('router')->getRoutes()->getByName($name);
    $request = Request::create(route($name), $send ? 'POST' : 'GET', $payload);
    $request->setRouteResolver(fn () => $route);
    $session = app('session')->driver('array');
    $request->setLaravelSession($session);
    $session->start();
    $request->setUserResolver(fn () => $staff);
    Auth::setUser($staff);
    app()->instance('request', $request);
    app('redirect')->setSession($session);

    return $request;
}

DB::beginTransaction();
try {
    foreach (['immigration', 'accommodation'] as $portal) {
        $staff = User::create([
            'name' => 'STAGING QA Compose',
            'email' => 'compose-qa-'.strtolower(Str::random(12)).'@example.test',
            'role' => $portal, 'is_active' => true, 'password' => Str::random(40),
        ]);
        $controller = app(ComposeController::class);
        $comms = app(CommunicationService::class);
        $index = compose($portal, $staff, false);
        $index->headers->set('X-Inertia', 'true');
        $response = $controller->index($index)->toResponse($index);
        expect($response->getStatusCode() === 200 && $response->getData(true)['props']['canCc'] === true,
            "{$portal} Compose did not enable CC");

        $subject = "Staging CC test - ".ucfirst($portal)." - TKT-X2FJLJ";
        $payload = [
            'emails' => [$to], 'cc' => [$cc], 'subject' => $subject,
            'body' => "<html><body><p>Hi Ken,</p><p>This is the requested CC test from the ".ucfirst($portal)
                ." Compose screen on staging. Please confirm this message arrived in both test inboxes.</p></body></html>",
        ];
        $request = compose($portal, $staff, true, $payload);
        expect($controller->send($request, $comms)->isRedirect(), "{$portal}: send did not redirect");
        $log = MessageLog::where('subject', $subject)->where('recipient_address', $to)->latest('id')->first();
        expect($log?->status === MessageLog::STATUS_SENT, "{$portal}: staging SMTP did not confirm acceptance");
        echo ucfirst($portal)." staging message accepted by SMTP.".PHP_EOL;
    }
} catch (Throwable $exception) {
    fwrite(STDERR, "Staging Compose test did not complete (".get_class($exception).").".PHP_EOL);
    $failed = true;
} finally {
    DB::rollBack();
}
exit(empty($failed) ? 0 : 1);
