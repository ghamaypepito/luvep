<?php

use App\Models\{Assessment, Lead, StudentIntake, User, VisaType};
use Illuminate\Support\Facades\{DB, Mail, Notification};
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$run = getenv('QA_RUN');
if (DB::connection()->getDatabaseName() !== 'epathways_staging'
    || rtrim(config('app.url'), '/') !== 'https://staging.epathways.co.nz'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);

$adminEmail = "qa-vif-admin-{$run}@example.test";
$sharedEmail = "qa-vif-family-{$run}@example.test";
$reference = "QA-VIF-{$run}";
Mail::fake();
Notification::fake();

try {
    if (getenv('QA_MODE') === 'cleanup') {
        if ($admin = User::where('email', $adminEmail)->first()) {
            $admin->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(64)])->saveQuietly();
            DB::table('sessions')->where('user_id', $admin->id)->delete();
        }
        Lead::where('email', $sharedEmail)->where('last_name', 'VIF QA Family')->get()->each->forceDelete();
        if ($intake = StudentIntake::where('intake_id', $reference)->where('email', $sharedEmail)->first()) {
            $intake->assessment()->delete();
            $intake->delete();
        }
        VisaType::where('code', $reference)->where('name', 'QA Student Visa '.$run)->delete();
        echo '{}';
        exit;
    }

    if (getenv('QA_MODE') !== 'setup' || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Services/Immigration/CaseSubmittedAssessments.php'))) {
        throw new RuntimeException('Wrong staging revision.');
    }
    $output = DB::transaction(function () use ($adminEmail, $sharedEmail, $reference, $run) {
        $password = Str::random(48);
        User::withoutEvents(fn () => User::create([
            'name' => 'VIF QA Administrator', 'email' => $adminEmail, 'password' => $password, 'role' => 'super_admin', 'is_active' => true,
        ]));
        $visa = VisaType::create([
            'code' => $reference, 'name' => 'QA Student Visa '.$run,
            'category' => 'Student', 'consultation_price_nzd' => 250, 'active' => true,
        ]);
        $familyCase = fn ($name, $dob, $source, $status) => Lead::withoutEvents(fn () => Lead::create([
            'first_name' => $name, 'last_name' => 'VIF QA Family', 'dob' => $dob,
            'email' => $sharedEmail, 'source' => $source, 'status' => $status,
            'lead_id' => Lead::generateLeadId(), 'tracking_code' => Lead::generateTrackingCode(),
            'is_immigration_case' => true, 'inz_visa_type' => $visa->name,
        ]));
        $older = $familyCase('Free Assessment', '1990-01-01', 'free-assessment', 'Submitted');
        $older->forceFill(['created_at' => '2026-10-04 01:00:00'])->saveQuietly();
        $student = $familyCase('Student Assessment', '2000-01-02', 'manual', 'Submitted');
        $draft = $familyCase('Draft Assessment', '2002-01-03', 'free-assessment', 'Draft');
        $intake = StudentIntake::create([
            'intake_id' => $reference, 'status' => 'Submitted', 'first_name' => $student->first_name,
            'family_name' => $student->last_name, 'email' => $sharedEmail, 'dob' => $student->dob,
        ]);
        Assessment::createForIntake($intake, $visa);
        return ['adminEmail' => $adminEmail, 'password' => $password, 'freeId' => $older->id,
            'studentId' => $student->id, 'draftId' => $draft->id, 'intakeId' => $intake->id];
    });
    echo json_encode($output, JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    fwrite(STDERR, 'Staging fixture failed: '.$e::class.' at line '.$e->getLine().PHP_EOL);
    exit(1);
}
