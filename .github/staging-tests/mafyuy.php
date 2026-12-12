<?php

use App\Http\Controllers\Portal\ImmigrationController;
use App\Jobs\EvaluateCaseFindings;
use App\Mail\TemplatedMessage;
use App\Models\CaseStepTemplate;
use App\Models\EmailAutomationMessage;
use App\Models\Lead;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\Immigration\CaseStepService;
use Database\Seeders\CaseStepTemplateSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

check(realpath(getcwd()) === '/var/www/epathways-staging', 'Unexpected working directory.');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
check(rtrim((string) config('app.url'), '/') === 'https://staging.epathways.co.nz'
    && DB::connection()->getDatabaseName() === 'epathways_staging', 'Staging isolation could not be verified.');

Mail::fake();
Bus::fake([EvaluateCaseFindings::class]);
$key = 'mafyuy_'.strtolower(Str::random(10));

function moveCase(Lead $lead, User $actor, bool $notify): void
{
    $request = Request::create(route('portal.immigration.cases.stage', $lead->id), 'POST', [
        'immigration_stage' => 'Visa Lodged',
        'notify' => $notify,
        'stage_note' => 'Synthetic staging check',
        'effective_on' => '2026-12-01',
    ]);
    $session = app('session')->driver('array');
    $request->setLaravelSession($session);
    $session->start();
    $request->setUserResolver(fn () => $actor);
    Auth::setUser($actor);
    app()->instance('request', $request);
    app('redirect')->setSession($session);
    check(app(ImmigrationController::class)->updateCaseStage($request, $lead->id)->isRedirect(), 'Stage change did not complete.');
}

DB::beginTransaction();
try {
    if (! CaseStepTemplate::where('stage', 'Visa Lodged')->exists()) {
        (new CaseStepTemplateSeeder)->run();
    }
    // Isolate the configured event inside the transaction. It is rolled back below.
    EmailAutomationMessage::where('event_key', 'immigration.stage.visa_lodged')->update(['enabled' => false]);
    MessageTemplate::create([
        'key' => $key, 'department' => 'immigration', 'name' => 'Synthetic lodged notification',
        'channels' => ['email'], 'email_subject' => 'Synthetic lodgement notice', 'email_body' => 'Synthetic check.',
        'is_active' => true,
    ]);
    EmailAutomationMessage::create([
        'event_key' => 'immigration.stage.visa_lodged', 'recipient' => 'client', 'template_key' => $key,
        'channel' => 'email', 'enabled' => true,
    ]);
    $actor = User::create([
        'name' => 'Staging QA Immigration', 'email' => $key.'-staff@example.test', 'role' => 'immigration_manager',
        'is_active' => true, 'password' => Str::random(40),
    ]);
    foreach (['legacy' => false, 'chain' => true] as $kind => $chained) {
        foreach (['send' => true, 'skip' => false] as $choice => $notify) {
            $case = Lead::create([
                'first_name' => 'Synthetic', 'last_name' => 'Applicant',
                'email' => "{$key}-{$kind}-{$choice}@example.test", 'is_immigration_case' => true,
                'immigration_stage' => 'Request to Lodge', 'inz_visa_type' => 'Student Visa',
            ]);
            if ($chained) {
                app(CaseStepService::class)->instantiate($case);
            }
            moveCase($case, $actor, $notify);
            $case->refresh();
            check($case->immigration_stage === 'Visa Lodged', "{$kind} {$choice}: stage was not saved.");
            check((collect($case->stage_history)->last()['effective_on'] ?? null) === '2026-12-01',
                "{$kind} {$choice}: effective date was not saved.");
            check($case->notes()->where('body', 'Stage → Visa Lodged: Synthetic staging check')->exists(),
                "{$kind} {$choice}: internal note was not saved.");
            moveCase($case, $actor, $notify);
            $count = Mail::queued(TemplatedMessage::class, fn ($mail) => $mail->hasTo($case->email)
                && $mail->subjectLine === 'Synthetic lodgement notice')->count();
            check($count === (int) $notify, "{$kind} {$choice}: unexpected queued email count.");
            echo "PASS: {$kind} {$choice}; stage, date, note and notification count verified.".PHP_EOL;
        }
    }
} catch (Throwable $failure) {
    fwrite(STDERR, $failure->getMessage().PHP_EOL);
    $failed = true;
} finally {
    DB::rollBack();
}
exit(empty($failed) ? 0 : 1);
