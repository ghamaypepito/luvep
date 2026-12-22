<?php

use App\Models\{ActivityLog, Lead, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-production') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$run = getenv('QA_RUN');
if (DB::connection()->getDatabaseName() !== 'epathways_production'
    || rtrim(config('app.url'), '/') !== 'https://luvep.com'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);

$staffEmail = "qa-atluec-live-admin-{$run}@example.test";
$clientEmail = "qa-atluec-live-client-{$run}@example.test";
$contactEmail = "qa-atluec-live-contact-{$run}@example.test";
$name = "Portal Live QA {$run} Client";
try {
    if (getenv('QA_MODE') === 'cleanup') {
        foreach (User::whereIn('email', [$staffEmail, $clientEmail])->get() as $user) {
            $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(64)])->saveQuietly();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->deleteQuietly();
        }
        Lead::where('email', $contactEmail)->where('last_name', 'Client')->get()->each->delete();
        echo '{}';
        exit;
    }

    if (! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Services/PortalPassphrase.php'))) {
        throw new RuntimeException('Wrong deployed revision.');
    }

    if (getenv('QA_MODE') === 'inspect') {
        $account = User::where('email', $clientEmail)->firstOrFail();
        $staff = User::where('email', $staffEmail)->firstOrFail();
        $log = ActivityLog::where('action', 'lead.portal_credentials.reset')
            ->where('entity_id', $account->lead_id)->where('user_id', $staff->id)->sole();
        echo json_encode(['audit' => $log->properties['account_id'] === $account->id]);
        exit;
    }

    if (getenv('QA_MODE') !== 'setup') exit(1);
    $output = DB::transaction(function () use ($staffEmail, $clientEmail, $contactEmail, $run, $name) {
        $staffPassword = Str::random(48);
        $oldPassword = Str::random(48);
        User::withoutEvents(fn () => User::create([
            'name' => 'Portal Live QA Administrator', 'email' => $staffEmail, 'password' => $staffPassword,
            'role' => 'admin', 'is_active' => true,
        ]));
        $lead = Lead::withoutEvents(fn () => Lead::create([
            'first_name' => "Portal Live QA {$run}", 'last_name' => 'Client', 'email' => $contactEmail,
            'portal_invitation_status' => 'accepted', 'portal_invitation_requested_at' => now(),
            'lead_id' => Lead::generateLeadId(), 'tracking_code' => Lead::generateTrackingCode(),
        ]));
        User::withoutEvents(fn () => User::create([
            'name' => $name, 'email' => $clientEmail, 'password' => $oldPassword,
            'lead_id' => $lead->id, 'role' => User::ROLE_LEAD, 'is_active' => true,
        ]));
        return ['staffEmail' => $staffEmail, 'staffPassword' => $staffPassword, 'name' => $name,
            'clientEmail' => $clientEmail, 'contactEmail' => $contactEmail, 'oldPassword' => $oldPassword, 'leadId' => $lead->id];
    });
    echo json_encode($output, JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    fwrite(STDERR, 'Live fixture failed: '.$e::class.' at line '.$e->getLine().PHP_EOL);
    exit(1);
}
