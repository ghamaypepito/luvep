<?php

use App\Models\AffiliateApplication;
use App\Models\ActivityLog;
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
    || ! preg_match('/^\d+-\d+$/D', $run ?: '') || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', $controller))
    || ! Illuminate\Support\Facades\Schema::hasColumn('affiliate_applications', 'portal_access_early_reason')) {
    fwrite(STDERR, "Unexpected staging host, database or revision.\n");
    exit(1);
}

$email = "qa-vbgybx-affiliate-{$run}@example.test";
$name = "Early Access Staging Partner";
$reason = "Urgent onboarding. The partner needs access while the agreement is being prepared.";
$emails = [
    'admin' => "qa-vbgybx-admin-{$run}@example.test",
    'education' => "qa-vbgybx-education-{$run}@example.test",
];

try {
    switch ($mode) {
        case 'ready':
            $result = [];
            break;

        case 'setup':
            $accounts = DB::transaction(function () use ($emails, $email, $name) {
                $accounts = [];
                foreach ($emails as $role => $address) {
                    $password = Str::random(48);
                    User::withoutEvents(fn () => User::create([
                        'name' => $role === 'admin' ? 'Staging Approving Admin' : 'Staging Education Staff', 'email' => $address, 'password' => $password,
                        'role' => $role, 'is_active' => true,
                    ]));
                    $accounts[$role] = ['email' => $address, 'password' => $password];
                }

                $partner = User::withoutEvents(fn () => User::create([
                    'name' => $name, 'email' => $email, 'password' => Str::random(48),
                    'role' => 'agent', 'is_active' => false,
                ]));
                AffiliateApplication::create([
                    'uuid' => (string) Str::uuid(), 'user_id' => $partner->id,
                    'name' => $name, 'email' => $email, 'phone' => '000000000', 'location' => 'New Zealand',
                    'decision' => 'approved', 'submitted_at' => now(), 'verified_at' => now(), 'consented_at' => now(),
                ]);

                return $accounts;
            });
            $partnerId = AffiliateApplication::where('email', $email)->sole()->user_id;
            $result = compact('origin', 'name', 'email', 'accounts', 'partnerId', 'reason');
            break;

        case 'password-test':
            $application = AffiliateApplication::where('email', $email)->where('name', $name)->sole();
            $partner = $application->user;
            if (! $application->activated_at || ! $application->portal_access_sent_at || ! $partner->is_active
                || $application->portalAccessApprover?->email !== $emails['admin'] || $application->portalAccessRequester?->email !== $emails['education']
                || $application->agreement_id || $application->agreement_signed_at || $application->portal_access_early_reason !== $reason
                || ! DB::table('password_reset_tokens')->where('email', $email)->exists()) {
                throw new RuntimeException('The approval did not activate the synthetic account and issue a setup token.');
            }
            $entry = ActivityLog::where('action', 'affiliate.portal_access.early_granted')
                ->where('entity_type', AffiliateApplication::class)->where('entity_id', $application->id)->sole();
            if ($entry->user_id !== $application->portal_access_approved_by || $entry->properties['reason'] !== $reason
                || ! $entry->created_at) {
                throw new RuntimeException('The early access audit record is missing or incorrect.');
            }
            // Use a fresh broker token for this disposable mailbox. The original email does not need to be opened.
            $token = Password::createToken($partner);
            $result = ['url' => route('password.reset', ['token' => $token, 'email' => $email]), 'password' => Str::random(40).'aA8!'];
            break;

        case 'cleanup':
            DB::transaction(function () use ($emails, $email, $name) {
                $application = AffiliateApplication::where('email', $email)->where('name', $name)->first();
                if ($application) {
                    ActivityLog::where('entity_type', AffiliateApplication::class)->where('entity_id', $application->id)
                        ->whereIn('action', ['affiliate.portal_access.requested', 'affiliate.portal_access.early_granted'])->delete();
                    $application->delete();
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
