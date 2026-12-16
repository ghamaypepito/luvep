<?php

use App\Models\AffiliateApplication;
use App\Models\AgentAgreement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
$controller = 'app/Http/Controllers/Admin/AffiliatePortalInvitationController.php';
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '') || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', $controller))) {
    fwrite(STDERR, "Unexpected staging host, database or revision.\n");
    exit(1);
}

$email = "qa-3tviib-affiliate-{$run}@example.test";
$name = "QA Affiliate {$run}";
$emails = [
    'admin' => "qa-3tviib-admin-{$run}@example.test",
    'education' => "qa-3tviib-education-{$run}@example.test",
];

try {
    switch ($mode) {
        case 'setup':
            $accounts = DB::transaction(function () use ($emails) {
                $accounts = [];
                foreach ($emails as $role => $address) {
                    $password = Str::random(48);
                    User::withoutEvents(fn () => User::create([
                        'name' => 'Affiliate Staging QA', 'email' => $address, 'password' => $password,
                        'role' => $role, 'is_active' => true,
                    ]));
                    $accounts[$role] = ['email' => $address, 'password' => $password];
                }

                return $accounts;
            });
            $result = compact('origin', 'name', 'email', 'accounts');
            break;

        case 'registration':
            $application = AffiliateApplication::where('email', $email)->where('name', $name)->sole();
            if (! $application->submitted_at || $application->user_id) {
                throw new RuntimeException('The public submission did not create a pending application.');
            }
            $result = ['url' => $application->signedUrl('status')];
            break;

        case 'signed-agreement':
            $result = DB::transaction(function () use ($email, $name) {
                $application = AffiliateApplication::where('email', $email)->where('name', $name)->lockForUpdate()->sole();
                $partner = $application->user;
                if (! $application->matchesPartner($partner) || $partner->is_active || ! $application->portal_access_requested_at) {
                    throw new RuntimeException('The synthetic partner is in an unexpected onboarding state.');
                }
                // Model a signed test agreement without executing a real agreement.
                $agreement = AgentAgreement::create([
                    'agent_id' => $partner->id, 'version' => 1, 'is_draft' => false, 'fields' => [],
                    'file_path' => 'synthetic-qa-agreement.pdf', 'original_name' => 'Synthetic QA agreement.pdf',
                    'agent_signed_at' => now(), 'company_signed_at' => now(), 'expires_on' => now()->addMonth(),
                ]);
                $application->update(['agreement_id' => $agreement->id, 'agreement_signed_at' => now()]);

                return [];
            });
            break;

        case 'password-test':
            $application = AffiliateApplication::where('email', $email)->where('name', $name)->sole();
            $partner = $application->user;
            if (! $application->activated_at || ! $application->portal_access_sent_at || ! $partner->is_active
                || $application->portalAccessApprover?->email !== $emails['admin'] || $application->portalAccessRequester?->email !== $emails['education']
                || ! DB::table('password_reset_tokens')->where('email', $email)->exists()) {
                throw new RuntimeException('The approval did not activate the synthetic account and issue a setup token.');
            }
            // Use a fresh broker token for this disposable mailbox. The original email does not need to be opened.
            $token = Password::createToken($partner);
            $result = ['url' => route('password.reset', ['token' => $token, 'email' => $email]), 'password' => Str::random(40).'aA8!'];
            break;

        case 'cleanup':
            DB::transaction(function () use ($emails, $email, $name) {
                $application = AffiliateApplication::where('email', $email)->where('name', $name)->first();
                $partnerId = $application?->user_id;
                $application?->delete();
                if ($partnerId !== null) {
                    AgentAgreement::where('agent_id', $partnerId)->where('file_path', 'synthetic-qa-agreement.pdf')->delete();
                }
                DB::table('password_reset_tokens')->where('email', $email)->delete();
                foreach (User::whereIn('email', [...array_values($emails), $email])->get() as $user) {
                    $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(64)])->saveQuietly();
                    DB::table('sessions')->where('user_id', $user->id)->delete();
                }
            });
            $result = [];
            break;

        default:
            throw new RuntimeException('Unknown QA mode.');
    }

    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Affiliate fixture failed: '.$error::class."\n");
    exit(1);
}
