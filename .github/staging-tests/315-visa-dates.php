<?php

use App\Models\Lead;
use App\Models\User;
use Illuminate\Support\Facades\DB;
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
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}

$source = "qa-315-{$run}";
$email = "{$source}@example.test";
$role = User::ROLE_IMMIGRATION_MANAGER;
$cases = Lead::where('source', $source)->where('last_name', 'Staging Example');

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($email, $role, $cases) {
            foreach (User::where('email', $email)->where('role', $role)->get() as $user) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            $fixtures = $cases->get();
            DB::table('visa_applications')->whereIn('lead_id', $fixtures->modelKeys())
                ->whereColumn('root_lead_id', 'lead_id')->where('sequence', 1)->delete();
            Lead::withoutEvents(fn () => $fixtures->each->forceDelete());

            $priorUser = User::where('email', 'qa-315-49436403716-1@example.test')->where('role', $role)
                ->where('name', 'Visa Dates QA Manager')->where('is_active', false)->first();
            if ($priorUser) {
                $priorCases = DB::table('case_audit_views')->where('viewer_id', $priorUser->id)->select('lead_id');
                DB::table('visa_applications')->whereIn('lead_id', $priorCases)
                    ->whereColumn('root_lead_id', 'lead_id')->where('sequence', 1)
                    ->whereNotIn('lead_id', DB::table('leads')->select('id'))->delete();
            }
        });
        echo "Temporary login disabled and synthetic cases removed.\n";
        exit(0);
    }

    if (! hash_equals((string) getenv('QA_SOURCE_HASH'), hash_file('sha256', 'app/Http/Controllers/Immigration/CaseProfileController.php'))) {
        throw new RuntimeException('The expected case profile controller is not deployed.');
    }

    $approval = '2026-12-08';
    $expiry = '2028-12-08';
    $decline = '2026-12-11';
    if ($mode === 'setup') {
        $password = Str::random(56);
        $caseIds = DB::transaction(function () use ($source, $email, $password, $role) {
            User::withoutEvents(fn () => User::create([
                'name' => 'Visa Dates QA Manager', 'email' => $email, 'password' => $password, 'role' => $role, 'is_active' => true,
            ]));
            $caseIds = [];
            $stages = ['Approved Visa' => 'Approved', 'Decline Visa' => 'Declined', 'Visa Lodged' => 'Lodged'];
            foreach ($stages as $stage => $label) {
                $caseIds[$label] = Lead::withoutEvents(fn () => Lead::create([
                    'first_name' => $label, 'last_name' => 'Staging Example', 'source' => $source,
                    'is_immigration_case' => true, 'immigration_stage' => $stage, 'inz_visa_type' => 'Student Visa (Fee Paying)',
                ]))->id;
            }

            return $caseIds;
        });
        echo json_encode(compact('origin', 'email', 'password', 'caseIds', 'approval', 'expiry', 'decline'), JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($mode !== 'verify') {
        exit(1);
    }

    $saved = $cases->get()->keyBy('first_name');
    if ($saved->count() !== 3 || $saved['Approved']->visa_expiry_on !== $expiry
        || $saved['Declined']->visa_expiry_on !== null || $saved['Lodged']->stage_history !== null
        || $saved['Approved']->stage_history[0]['effective_on'] !== $approval
        || $saved['Declined']->stage_history[0]['effective_on'] !== $decline
        || $saved->contains(fn (Lead $lead) => $lead->email !== null)) {
        throw new RuntimeException('The staged visa dates or original contact fields did not reconcile.');
    }
    echo "Staging database confirmed approval, expiry and decline dates on the correct cases.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Visa date fixture failed ('.$error::class.').'.PHP_EOL);
    exit(1);
}
