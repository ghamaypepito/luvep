<?php

use App\Models\ActivityLog;
use App\Models\AgentAgreement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$run = getenv('QA_RUN');
$origin = 'https://staging.epathways.co.nz';
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '') || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Services/AgentAgreementService.php'))
    || ! hash_equals((string) getenv('QA_VIEW_HASH'), hash_file('sha256', 'resources/views/agreements/affiliate-agreement.blade.php'))) {
    fwrite(STDERR, "Unexpected staging database or code revision.\n");
    exit(1);
}

$email = "agreement-admin-{$run}@example.test";
$partnerEmail = "agreement-partner-{$run}@example.test";
try {
    switch (getenv('QA_MODE')) {
        case 'setup':
            $password = Str::random(48);
            $result = DB::transaction(function () use ($email, $password, $partnerEmail, $origin) {
                User::withoutEvents(fn () => User::create([
                    'name' => 'Agreement Staging QA Admin', 'email' => $email, 'password' => $password,
                    'role' => 'admin', 'is_active' => true,
                ]));
                $partner = User::withoutEvents(fn () => User::create([
                    'name' => 'Example Affiliate Partner', 'email' => $partnerEmail, 'password' => Str::random(48),
                    'location' => 'Example City', 'role' => 'agent', 'is_active' => true,
                ]));
                return ['id' => $partner->id, 'origin' => $origin, 'email' => $email, 'password' => $password];
            });
            break;

        case 'check':
            $partner = User::where('email', $partnerEmail)->where('role', 'agent')->sole();
            $versions = AgentAgreement::where('agent_id', $partner->id)->orderBy('version')->get();
            if ($versions->count() !== 4 || $versions->contains(fn ($version) => $version->is_draft || ! $version->issued_file_path)) {
                throw new RuntimeException('Expected four issued agreement versions.');
            }
            $result = $versions->pluck('template_key')->all();
            break;

        case 'cleanup':
            $staff = User::where('email', $email)->where('role', 'admin')->first();
            if ($staff) {
                ActivityLog::where('user_id', $staff->id)->where('action', 'like', 'affiliate.agreement.%')->delete();
                $staff->update(['is_active' => false, 'remember_token' => null, 'password' => Str::random(48)]);
            }
            $partner = User::where('email', $partnerEmail)->where('role', 'agent')->first();
            if ($partner) {
                foreach (AgentAgreement::where('agent_id', $partner->id)->get() as $version) {
                    Storage::disk('local')->delete(array_values(array_filter([$version->file_path, $version->issued_file_path])));
                    $version->delete();
                }
                $partner->update(['is_active' => false, 'remember_token' => null, 'password' => Str::random(48)]);
                $partner->delete();
            }
            $result = [];
            break;

        default:
            throw new RuntimeException('Unknown QA mode.');
    }
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging agreement fixture failed at line '.$error->getLine().': '.get_class($error)."\n");
    exit(1);
}
