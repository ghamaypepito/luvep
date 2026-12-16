<?php

use App\Models\Lead;
use App\Models\User;
use App\Models\VisaType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
$origin = 'https://staging.epathways.co.nz';
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}

$code = 'QAMED'.str_replace('-', '_', $run);
$visaName = "Synthetic Visitor Extension {$run}";
$managerEmail = "qa-cfhokq-{$run}-manager@example.test";
$clientEmail = "qa-cfhokq-{$run}-client@example.test";

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($managerEmail, $clientEmail, $code, $visaName) {
            foreach (User::where(fn ($query) => $query->where('email', $managerEmail)->where('role', User::ROLE_IMMIGRATION_MANAGER))
                ->orWhere(fn ($query) => $query->where('email', $clientEmail)->where('role', User::ROLE_LEAD))->get() as $user) {
                $user->forceFill(['is_active' => false, 'lead_id' => null, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            DB::table('leads')->where('email', $clientEmail)->where('inz_visa_type', $visaName)->delete();
            DB::table('visa_types')->where('code', $code)->where('name', $visaName)->delete();
        });
        echo "Removed synthetic staging records and disabled both temporary accounts.\n";
        exit(0);
    }

    $manifest = json_decode(file_get_contents('public/build/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    if ($mode !== 'setup' || ($manifest['resources/js/pages/portal/immigration/VisaTypes.jsx']['file'] ?? '') === '') {
        throw new RuntimeException('The compiled staging visa editor is unavailable.');
    }

    $password = Str::random(56);
    $fixture = DB::transaction(function () use ($code, $visaName, $managerEmail, $clientEmail, $password) {
        $visa = VisaType::create([
            'code' => $code, 'name' => $visaName, 'consultation_price_nzd' => 250,
            'consultation_duration_minutes' => 60, 'estimated_minutes' => 15, 'icon' => 'Globe',
            'active' => true, 'checklist_items' => [
                ['key' => 'passport', 'label' => 'Existing passport', 'category' => 'Identity', 'required' => true],
            ],
        ]);
        $lead = Lead::withoutEvents(fn () => Lead::create([
            'first_name' => 'Synthetic', 'last_name' => 'Visa Checklist QA',
            'email' => $clientEmail, 'is_immigration_case' => true, 'inz_visa_type' => $visaName,
            'status' => 'New Leads',
        ]));
        User::withoutEvents(fn () => User::create([
            'name' => 'Synthetic Immigration Manager QA', 'email' => $managerEmail,
            'password' => $password, 'role' => User::ROLE_IMMIGRATION_MANAGER, 'is_active' => true,
        ]));
        User::withoutEvents(fn () => User::create([
            'name' => 'Synthetic Applicant QA', 'email' => $clientEmail, 'lead_id' => $lead->id,
            'password' => $password, 'role' => User::ROLE_LEAD, 'is_active' => true,
        ]));
        return ['visaId' => $visa->id, 'leadId' => $lead->id];
    });
    echo json_encode($fixture + compact('origin','managerEmail','clientEmail','password','visaName'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging fixture failed ('.$error::class.' at '.basename($error->getFile()).':'.$error->getLine().').'.PHP_EOL);
    exit(1);
}
