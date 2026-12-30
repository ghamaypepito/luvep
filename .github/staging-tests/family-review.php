<?php

use App\Models\{Lead, User, VisaType};
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
$origin = 'https://staging.epathways.co.nz';
if (realpath(getcwd()) !== '/var/www/epathways-staging' || !preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging') exit(1);

$staffEmail = "qa-family-admin-{$run}@example.test";
$clientEmail = "qa-family-primary-{$run}@example.test";
$soloEmail = "qa-family-solo-{$run}@example.test";
$visaCode = "QA-FR-{$run}";

if ($mode === 'cleanup') {
    DB::transaction(function () use ($staffEmail, $clientEmail, $soloEmail, $visaCode) {
        Lead::withTrashed()->whereIn('email', [$clientEmail, $soloEmail])->get()->each(fn ($case) => $case->forceDeleteQuietly());
        User::withTrashed()->whereIn('email', [$staffEmail, $clientEmail, $soloEmail])->get()->each(function ($user) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->forceDeleteQuietly();
        });
        VisaType::where('code', $visaCode)->get()->each(fn ($visa) => $visa->forceDeleteQuietly());
    });
    exit;
}

if ($mode !== 'setup' || !hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Services/Immigration/FamilyAssessmentAccess.php'))) {
    throw new RuntimeException('Wrong staging revision.');
}
$password = Str::random(64);
$fixture = DB::transaction(function () use ($staffEmail, $clientEmail, $soloEmail, $visaCode, $password, $run) {
    $createUser = fn (string $name, string $email, string $role, ?int $leadId = null) => User::withoutEvents(fn () => User::create([
        'name' => $name, 'email' => $email, 'role' => $role, 'lead_id' => $leadId, 'is_active' => true, 'password' => $password,
    ]));
    $createUser('Family QA Admin', $staffEmail, User::ROLE_ADMIN);
    $visa = VisaType::create(['code' => $visaCode, 'name' => "QA Visitor Visa {$run}", 'category' => 'Visitor', 'active' => false]);
    $createCase = fn (string $name, string $email, string $status, ?int $sharedWith = null) => Lead::withoutEvents(fn () => Lead::forceCreate([
        'lead_id' => Lead::generateLeadId(), 'first_name' => $name, 'last_name' => 'QA Example',
        'email' => $email, 'is_immigration_case' => true, 'inz_visa_type' => $visa->name,
        'portal_invitation_status' => $status, 'family_assessment_user_id' => $sharedWith,
        'portal_invitation_requested_at' => now(),
    ]));
    $primary = $createCase('Primary', $clientEmail, 'accepted');
    $login = $createUser('Primary QA Example', $clientEmail, User::ROLE_LEAD, $primary->id);
    $createCase('Approved', $clientEmail, 'accepted', $login->id);
    $pending = $createCase('Pending', $clientEmail, 'pending');
    $solo = $createCase('Solo', $soloEmail, 'accepted');
    $createUser('Solo QA Example', $soloEmail, User::ROLE_LEAD, $solo->id);
    return ['primaryId' => $primary->id, 'pendingId' => $pending->id];
});
echo json_encode(compact('origin', 'staffEmail', 'clientEmail', 'soloEmail', 'password') + $fixture, JSON_THROW_ON_ERROR);
