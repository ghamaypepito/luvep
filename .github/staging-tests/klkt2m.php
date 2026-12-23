<?php

use App\Models\AgentAgreement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$origin = 'https://staging.epathways.co.nz';
$run = getenv('QA_RUN');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);

$adminEmail = "qa-klkt2m-staff-{$run}@example.test";
$agentEmail = "qa-klkt2m-partner-{$run}@example.test";
$otherEmail = "qa-klkt2m-second-{$run}@example.test";
$mode = getenv('QA_MODE');

try {
    if ($mode === 'cleanup') {
        foreach (User::whereIn('email', [$adminEmail, $agentEmail, $otherEmail])->get() as $user) {
            foreach (AgentAgreement::where('agent_id', $user->id)->get() as $agreement) {
                Storage::disk('local')->delete(array_unique(array_filter([$agreement->file_path, $agreement->issued_file_path])));
                $agreement->delete();
            }
            $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(64)])->saveQuietly();
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        echo '{}';
        exit;
    }

    if ($mode === 'inspect') {
        $agent = User::where('email', $agentEmail)->firstOrFail();
        $agreements = AgentAgreement::where('agent_id', $agent->id)->get();
        echo json_encode([
            'count' => $agreements->count(),
            'id' => $agreements->first()?->id,
            'draft' => $agreements->first()?->is_draft,
            'template' => $agreements->first()?->template_key,
        ], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($mode !== 'setup' || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Services/AffiliateAgreementTemplates.php'))) {
        throw new RuntimeException('Wrong staging revision.');
    }
    $password = Str::random(48);
    $result = DB::transaction(function () use ($origin, $adminEmail, $agentEmail, $otherEmail, $password) {
        User::withoutEvents(fn () => User::create([
            'name' => 'Corporate Agreement QA', 'email' => $adminEmail, 'password' => $password,
            'role' => 'super_admin', 'is_active' => true,
        ]));
        $agent = User::withoutEvents(fn () => User::create([
            'name' => 'Harbour Education QA Ltd', 'email' => $agentEmail,
            'password' => Str::random(48), 'role' => 'agent', 'is_active' => false,
        ]));
        $other = User::withoutEvents(fn () => User::create([
            'name' => 'Kauri Education QA Ltd', 'email' => $otherEmail,
            'password' => Str::random(48), 'role' => 'agent', 'is_active' => false,
        ]));
        return compact('origin', 'adminEmail', 'password') + ['agentId' => $agent->id, 'otherId' => $other->id];
    });
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Corporate staging fixture failed ('.$error::class.').'.PHP_EOL);
    exit(1);
}
