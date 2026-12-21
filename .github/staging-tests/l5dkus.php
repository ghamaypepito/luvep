<?php

use App\Http\Controllers\Admin\AffiliatePortalInvitationController;
use App\Mail\AffiliatePortalCredentials;
use App\Models\AffiliateApplication;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

$isolated = getenv('QA_ISOLATED') === '1';
$release = getenv('QA_RELEASE');
$mode = getenv('QA_MODE');
$directory = $release ? '/var/www/epathways-production' : '/var/www/epathways-staging';
if (! $isolated && realpath(getcwd()) !== $directory) exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$origin = $isolated ? 'http://127.0.0.1:8020' : ($release ? 'https://luvep.com' : 'https://staging.epathways.co.nz');
$run = getenv('QA_RUN');
$allowedDatabase = $isolated
    ? $app->environment('testing') && DB::connection()->getDriverName() === 'sqlite'
        && DB::connection()->getDatabaseName() === getcwd().'/database/qa-l5dkus.sqlite'
    : ($release
        ? $app->environment('production') && DB::connection()->getDatabaseName() !== 'epathways_staging'
        : DB::connection()->getDatabaseName() === 'epathways_staging');
if (rtrim(config('app.url'), '/') !== $origin || ! $allowedDatabase
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);
if ($release && $mode !== 'cleanup') {
    $marker = is_file('.deployment-source.json') ? json_decode(file_get_contents('.deployment-source.json'), true) : null;
    if (($marker['repository'] ?? null) !== 'ghamaypepito/luvep' || ($marker['commit'] ?? null) !== $release) exit(1);
}
$addresses = [];
foreach (['admin', 'company', 'one', 'two', 'unlinked'] as $kind) {
    $addresses[$kind] = "qa-l5-{$kind}-{$run}@example.test";
}
$name = "QA Affiliate Company {$run}";
Mail::fake();
try {
    if ($mode === 'cleanup') {
        AffiliateApplication::whereIn('email', [$addresses['company'], $addresses['unlinked']])->delete();
        foreach (User::withTrashed()->whereIn('email', array_values($addresses))->get() as $user) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->forceFill(['is_active' => false, 'password' => Str::random(64), 'remember_token' => null])->saveQuietly();
            if (! $user->trashed()) $user->deleteQuietly();
        }
        echo '{}';
        exit;
    }
    if (! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Http/Controllers/Admin/AffiliatePortalInvitationController.php'))) {
        throw new RuntimeException('The environment is on a different revision.');
    }
    if ($mode === 'setup') {
        $password = Str::random(48);
        $result = DB::transaction(function () use ($addresses, $name, $password, $origin) {
            $admin = User::withoutEvents(fn () => User::create(['name' => 'Affiliate QA Admin', 'email' => $addresses['admin'],
                'password' => $password, 'role' => 'super_admin', 'is_active' => true]));
            $company = User::withoutEvents(fn () => User::create(['name' => $name, 'email' => $addresses['company'],
                'password' => Str::random(48), 'role' => User::ROLE_AGENT, 'is_active' => true]));
            foreach (['one' => 'QA Representative One', 'two' => 'QA Representative Two'] as $key => $label) {
                $user = User::withoutEvents(fn () => User::create(['name' => $label, 'email' => $addresses[$key],
                    'password' => Str::random(48), 'role' => User::ROLE_SUB_AGENT, 'is_active' => false, 'parent_agent_id' => $company->id]));
                $user->forceFill(['affiliate_company_representative' => true])->saveQuietly();
            }
            $fields = ['phone' => '0210000000', 'location' => 'Auckland', 'submitted_at' => now()];
            AffiliateApplication::create(['uuid' => (string) Str::uuid(), 'name' => $name, 'company' => $name, 'applicant_type' => 'company',
                'email' => $company->email, 'user_id' => $company->id, 'decision' => 'approved', 'verified_at' => now(), 'activated_at' => now(),
                'portal_access_requested_at' => now(), 'portal_access_requested_by' => $admin->id, 'portal_access_approved_by' => $admin->id] + $fields);
            AffiliateApplication::create(['uuid' => (string) Str::uuid(), 'name' => 'QA Unlinked Application',
                'email' => $addresses['unlinked']] + $fields);

            return compact('addresses', 'name', 'password');
        });
    } elseif ($mode === 'generate') {
        $data = json_decode(base64_decode((string) getenv('QA_PAYLOAD'), true), true, flags: JSON_THROW_ON_ERROR);
        if (! in_array($data['kind'] ?? null, ['company', 'one', 'two'], true)) throw new RuntimeException('Unexpected test recipient.');
        $admin = User::where('email', $addresses['admin'])->sole();
        $parent = User::where('email', $addresses['company'])->sole();
        $recipient = User::where('email', $addresses[$data['kind']])->sole();
        $request = Request::create($origin.'/admin/portal-invitations/affiliates', 'POST', ['confirm_reset' => false]);
        $request->setUserResolver(fn () => $admin);
        auth()->setUser($admin);
        $app->instance('request', $request);
        $result = app(AffiliatePortalInvitationController::class)->generateCredentials($request, $parent,
            $recipient->is($parent) ? null : $recipient->id)->getData(true);
        $mail = Mail::sent(AffiliatePortalCredentials::class)->sole();
        if (! $mail->hasTo($recipient->email) || ! $mail->hasCc('eireen@dimmigration.co') || $mail->instructions !== $result['instructions']) {
            throw new RuntimeException('Captured email recipient or CC did not match.');
        }
    } else {
        throw new RuntimeException('Unexpected fixture mode.');
    }
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Affiliate QA failed during '.$mode.' ('.$error::class.' at '.basename($error->getFile()).':'.$error->getLine().').'.PHP_EOL);
    exit(1);
}
