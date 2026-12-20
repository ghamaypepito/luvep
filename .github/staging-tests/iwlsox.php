<?php
use App\Http\Controllers\AffiliateApplicationController;
use App\Models\AffiliateApplication;
use App\Models\User;
use App\Services\AffiliateOnboarding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$origin = 'https://staging.epathways.co.nz';
$run = getenv('QA_RUN');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);

$tag = "IWLSOX {$run}";
$adminEmail = "qa-iwlsox-admin-{$run}@example.test";
$individual = ['name' => "Jamie Taylor {$tag}", 'email' => "qa-iwlsox-individual-{$run}@example.test"];
$company = ['name' => "Harbour Education {$tag}", 'email' => "qa-iwlsox-company-{$run}@example.test"];
$unlinked = ['name' => "Unlinked application {$tag}", 'email' => "qa-iwlsox-unlinked-{$run}@example.test"];
Mail::fake();
try {
    $mode = getenv('QA_MODE');
    $result = [];
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($adminEmail, $individual, $company, $unlinked) {
            foreach ([$individual, $company, $unlinked] as $fixture) {
                AffiliateApplication::where('email', $fixture['email'])->where('name', $fixture['name'])->delete();
            }
            foreach (User::withTrashed()->whereIn('email', [$adminEmail, $individual['email'], $company['email']])->get() as $user) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(64)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
        });
    } elseif ($mode === 'setup') {
        $file = 'app/Http/Controllers/Admin/AffiliateApplicationController.php';
        if (! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', $file))) throw new RuntimeException('Wrong staging revision.');
        $password = Str::random(48);
        User::withoutEvents(fn () => User::create([
            'name' => 'Affiliate Staging QA', 'email' => $adminEmail, 'password' => $password, 'role' => 'admin', 'is_active' => true,
        ]));
        AffiliateApplication::create($unlinked + [
            'uuid' => (string) Str::uuid(), 'phone' => '', 'location' => '', 'consented_at' => now(), 'verified_at' => now(),
        ]);
        $result = compact('origin', 'tag', 'adminEmail', 'password', 'individual', 'company', 'unlinked');
    } elseif ($mode === 'register') {
        $payload = json_decode(base64_decode((string) getenv('QA_PAYLOAD'), true), true, flags: JSON_THROW_ON_ERROR);
        $type = $payload['applicant_type'] ?? null;
        $expected = match ($type) { 'individual' => $individual, 'company' => $company };
        if (($payload['name'] ?? null) !== $expected['name'] || ($payload['email'] ?? null) !== $expected['email']) {
            throw new RuntimeException('Unexpected form input.');
        }
        $request = Request::create($origin.'/affiliate/apply', 'POST', $payload);
        $session = app('session')->driver('array');
        $session->start();
        $request->setLaravelSession($session);
        $app->instance('request', $request);
        $app['redirect']->setSession($session);
        app(AffiliateApplicationController::class)->store($request, app(AffiliateOnboarding::class));
        $application = AffiliateApplication::where('email', $expected['email'])->sole();
        if ($application->applicant_type !== $type || $application->name !== $expected['name']) throw new RuntimeException('Type or name was not saved.');
        $result = ['url' => $application->signedUrl('status')];
    } elseif ($mode === 'approve') {
        $staff = User::where('email', $adminEmail)->sole();
        auth()->setUser($staff);
        foreach ([$individual, $company] as $record) {
            $application = AffiliateApplication::where('email', $record['email'])->sole();
            app(AffiliateOnboarding::class)->review($application, $staff, true);
            $application->refresh();
            $partner = $application->user;
            if ($partner->name !== $record['name'] || $partner->is_active) throw new RuntimeException('Unexpected approved account.');
            if ($record === $individual) {
                $partner->update(['is_active' => true]);
                $application->update(['activated_at' => now()]);
            }
        }
    } else {
        throw new RuntimeException('Unknown fixture mode.');
    }
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Affiliate staging fixture failed: '.$error::class.PHP_EOL);
    exit(1);
}
