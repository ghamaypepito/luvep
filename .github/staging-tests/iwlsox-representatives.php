<?php

use App\Http\Controllers\Admin\AffiliateApplicationController;
use App\Http\Controllers\Admin\AffiliateCompanyController;
use App\Mail\AffiliateApplicationMail;
use App\Mail\AffiliatePortalSetup;
use App\Models\AffiliateApplication;
use App\Models\User;
use App\Services\AffiliateOnboarding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

$isolated = getenv('QA_ISOLATED') === '1';
if (! $isolated && realpath(getcwd()) !== '/var/www/epathways-production') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$origin = $isolated ? 'http://127.0.0.1:8020' : 'https://luvep.com';
$run = getenv('QA_RUN');
$allowedDatabase = $isolated
    ? $app->environment('testing') && DB::connection()->getDriverName() === 'sqlite'
        && DB::connection()->getDatabaseName() === getcwd().'/database/qa-iw-company.sqlite'
    : $app->environment('production') && DB::connection()->getDatabaseName() !== 'epathways_staging';
if (! $isolated && getenv('QA_MODE') !== 'cleanup') {
    $marker = is_file('.deployment-source.json') ? json_decode(file_get_contents('.deployment-source.json'), true) : null;
    if (($marker['repository'] ?? null) !== 'ghamaypepito/luvep'
        || ($marker['commit'] ?? null) !== getenv('QA_DEPLOYED_SHA')) exit(1);
}
if (rtrim(config('app.url'), '/') !== $origin || ! $allowedDatabase
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);

$adminEmail = "qa-iw-admin-{$run}@example.test";
$companyEmail = "qa-iw-partner-{$run}@example.test";
$representatives = ["qa-iw-one-{$run}@example.test", "qa-iw-two-{$run}@example.test", "qa-iw-one-edited-{$run}@example.test"];
$applications = ["qa-iw-send-company-{$run}@example.test", "qa-iw-defer-individual-{$run}@example.test"];
$companyName = "QA Harbour Education {$run}";
Mail::fake();
try {
    $mode = getenv('QA_MODE');
    if ($mode === 'cleanup') {
        AffiliateApplication::whereIn('email', [$companyEmail, ...$applications])->delete();
        $emails = [$adminEmail, $companyEmail, ...$representatives, ...$applications];
        foreach (User::withTrashed()->whereIn('email', $emails)->get() as $user) {
            $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(64)])->saveQuietly();
            if (! $isolated) DB::table('sessions')->where('user_id', $user->id)->delete();
            Illuminate\Support\Facades\Password::deleteToken($user);
            if (! $user->trashed()) $user->deleteQuietly();
        }
        echo '{}';
        exit;
    }
    if (! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Http/Controllers/Admin/AffiliateCompanyController.php'))) {
        throw new RuntimeException('Wrong production revision.');
    }
    if ($mode === 'setup') {
        $password = Str::random(48);
        $company = DB::transaction(function () use ($adminEmail, $password, $companyEmail, $companyName) {
            User::withoutEvents(fn () => User::create([
                'name' => 'Affiliate production QA', 'email' => $adminEmail, 'password' => $password, 'role' => 'super_admin', 'is_active' => true,
            ]));
            $owner = User::withoutEvents(fn () => User::create([
                'name' => $companyName, 'email' => $companyEmail, 'password' => Str::random(64), 'role' => 'agent', 'is_active' => true,
            ]));
            return AffiliateApplication::create([
                'uuid' => (string) Str::uuid(), 'name' => $companyName, 'company' => $companyName, 'email' => $companyEmail,
                'phone' => '0210000000', 'location' => 'Auckland', 'applicant_type' => 'company', 'decision' => 'approved',
                'verified_at' => now(), 'consented_at' => now(), 'submitted_at' => now(), 'activated_at' => now(), 'user_id' => $owner->id,
            ]);
        });
        $companyId = $company->id;
        $result = compact('origin', 'adminEmail', 'password', 'companyName', 'companyId', 'representatives', 'applications');
    } else {
        $staff = User::where('email', $adminEmail)->sole();
        auth()->setUser($staff);
        $data = json_decode(base64_decode((string) getenv('QA_PAYLOAD'), true), true, flags: JSON_THROW_ON_ERROR);
        $request = Request::create($origin.'/admin/agents/applications/register', 'POST', $data);
        $session = app('session')->driver('array');
        $session->start();
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $staff);
        $app->instance('request', $request);
        $app['redirect']->setSession($session);
        if ($mode === 'send') {
            if (($data['email'] ?? null) !== $applications[0] || ($data['verification'] ?? null) !== 'send'
                || ($data['applicant_type'] ?? null) !== 'company') throw new RuntimeException('Unexpected test registration.');
            app(AffiliateApplicationController::class)->store($request, app(AffiliateOnboarding::class));
            $application = AffiliateApplication::where('email', $applications[0])->sole();
            if ($application->verified_at || $application->canReview()) throw new RuntimeException('Email was prematurely verified.');
            if (Mail::queued(AffiliateApplicationMail::class, fn ($mail) => $mail->hasTo($applications[0]))->count() !== 1) {
                throw new RuntimeException('Expected one captured verification email.');
            }
            $result = ['registration' => '/admin/agents/applications/'.$application->id];
        } elseif ($mode === 'invite') {
            if (! in_array($data['email'] ?? null, $representatives, true)) throw new RuntimeException('Unexpected test representative.');
            $company = AffiliateApplication::where('email', $companyEmail)->sole();
            $representative = User::where('email', $data['email'])->where('parent_agent_id', $company->user_id)->sole();
            app(AffiliateCompanyController::class)->inviteRepresentative($company, $representative->id);
            $mail = Mail::sent(AffiliatePortalSetup::class, fn ($item) => $item->hasTo($representative->email))->sole();
            $result = ['setupUrl' => $mail->setupUrl];
        } elseif ($mode === 'verify') {
            foreach ([$representatives[2], $representatives[1]] as $email) {
                $user = User::where('email', $email)->sole();
                if (! $user->companyRepresentativePortalAvailable()) throw new RuntimeException('Representative did not finish password setup.');
            }
            $deferred = AffiliateApplication::where('email', $applications[1])->sole();
            if ($deferred->verified_at || ! $deferred->verification_deferred_at || $deferred->decision !== 'approved'
                || ! $deferred->user || $deferred->user->is_active) throw new RuntimeException('Deferred registration state was incorrect.');
            $result = ['verified' => true];
        } else {
            throw new RuntimeException('Unknown fixture mode.');
        }
    }
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Affiliate production fixture failed during '.$mode.' ('.$error::class.' at '.basename($error->getFile()).':'.$error->getLine().').'.PHP_EOL);
    exit(1);
}
