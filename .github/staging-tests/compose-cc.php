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
use Illuminate\Validation\ValidationException;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function expect(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$port = (int) getenv('COMPOSE_QA_SMTP_PORT');
expect(realpath(getcwd()) === '/var/www/epathways-staging'
    && rtrim((string) config('app.url'), '/') === 'https://staging.epathways.co.nz'
    && DB::connection()->getDatabaseName() === 'epathways_staging'
    && $port >= 1024 && $port <= 65535, 'Staging isolation check failed');

config([
    'mail.default' => 'compose_qa',
    'mail.mailers.compose_qa' => ['transport' => 'smtp', 'scheme' => 'smtp', 'host' => '127.0.0.1', 'port' => $port, 'timeout' => 15],
    'mail.from' => ['address' => 'staging-qa@example.test', 'name' => 'Staging QA'],
    'queue.default' => 'sync',
    'queue.connections.sync.after_commit' => false,
]);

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

        $payload = ['emails' => ['compose-qa-to@example.test'], 'body' => '<html><body>Staging QA only</body></html>'];
        try {
            $controller->send(compose($portal, $staff, true, $payload + ['cc' => ['invalid-address']]), $comms);
            throw new RuntimeException("{$portal} accepted an invalid CC");
        } catch (ValidationException $exception) {
            expect(isset($exception->errors()['cc.0']), "{$portal} returned an unexpected validation error");
        }
        foreach (['blank' => [], 'multiple' => ['compose-qa-copy@example.test', 'COMPOSE-QA-COPY@example.test', 'compose-qa-extra@example.test', 'COMPOSE-QA-TO@example.test']] as $case => $cc) {
            $subject = "TKT-X2FJLJ {$portal} {$case}";
            $request = compose($portal, $staff, true, $payload + ['subject' => $subject] + ($cc ? ['cc' => $cc] : []));
            expect($controller->send($request, $comms)->isRedirect(), "{$portal} {$case}: send did not redirect");
            $log = MessageLog::where('subject', $subject)->where('recipient_address', 'compose-qa-to@example.test')->latest('id')->first();
            expect($log?->status === MessageLog::STATUS_SENT, "{$portal} {$case}: mail transport did not record delivery");
        }
    }
} catch (Throwable $exception) {
    fwrite(STDERR, get_class($exception).": ".$exception->getMessage().PHP_EOL);
    $failed = true;
} finally {
    DB::rollBack();
}
exit(empty($failed) ? 0 : 1);
