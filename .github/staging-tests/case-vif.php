<?php

use App\Http\Controllers\Immigration\CaseVifController;
use App\Mail\PrivateCaseVif;
use App\Models\{Assessment, CaseDependent, CaseVifLink, Lead, StudentIntake, User, VisaType};
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Mail};
use Illuminate\Support\Str;

$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
$origin = 'https://staging.epathways.co.nz';
if (realpath(getcwd()) !== '/var/www/epathways-staging' || !preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging') exit(1);

$staffEmail = "qa-vif-staff-{$run}@example.test";
$clientEmail = "qa-vif-family-{$run}@example.test";
$codes = ["QA-VIF-{$run}", "QA-VIF-D-{$run}"];
$reference = "ST-VIF-{$run}";

try {
    if ($mode === 'cleanup') {
        foreach (Lead::withTrashed()->where('email', $clientEmail)->get() as $case) {
            CaseVifLink::where('lead_id', $case->id)->delete();
            CaseDependent::where('lead_id', $case->id)->delete();
            $case->forceDeleteQuietly();
        }
        foreach (StudentIntake::where('email', $clientEmail)->get() as $source) {
            Assessment::whereMorphedTo('intakeable', $source)->delete();
            $source->deleteQuietly();
        }
        VisaType::whereIn('code', $codes)->get()->each(fn ($visa) => $visa->forceDeleteQuietly());
        User::where('email', $staffEmail)->get()->each(function ($staff) {
            DB::table('sessions')->where('user_id', $staff->id)->delete();
            $staff->forceDeleteQuietly();
        });
        exit;
    }
    if ($mode !== 'setup' || !hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Http/Controllers/Immigration/CaseVifController.php'))) throw new RuntimeException('Wrong staging revision.');
    $password = Str::random(64);
    $staff = User::withoutEvents(fn () => User::create([
        'name' => 'VIF QA Staff', 'email' => $staffEmail, 'password' => $password, 'role' => User::ROLE_ADMIN, 'is_active' => true,
    ]));
    $visa = VisaType::create(['code' => $codes[0], 'name' => 'QA Student Visa', 'category' => 'Student', 'active' => false]);
    $dependentVisa = VisaType::create(['code' => $codes[1], 'name' => 'QA Dependent Student Visa', 'category' => 'Student', 'active' => false]);
    $case = Lead::withoutEvents(fn () => Lead::create([
        'lead_id' => Lead::generateLeadId(), 'first_name' => 'Riley', 'last_name' => 'QA Example', 'email' => $clientEmail,
        'dob' => '1998-02-11', 'is_immigration_case' => true, 'inz_visa_type' => $visa->name,
    ]));
    CaseDependent::create(['lead_id' => $case->id, 'visa_type_id' => $dependentVisa->id, 'relationship' => 'child',
        'first_name' => 'Alex', 'family_name' => 'QA Example', 'dob' => '2009-04-13']);
    $source = StudentIntake::create(['intake_id' => $reference, 'first_name' => 'Alex', 'family_name' => 'QA Example',
        'email' => $clientEmail, 'dob' => '2009-04-13', 'status' => 'Submitted']);
    Assessment::createForIntake($source, $dependentVisa);

    Auth::setUser($staff);
    Mail::fake();
    $request = Request::create("/portal/immigration/cases/{$case->id}/vif/request", 'POST', ['visa_type_id' => $visa->id, 'recipient' => $clientEmail]);
    $request->setUserResolver(fn () => $staff);
    $app->instance('request', $request);
    $app->make(CaseVifController::class)->requestForm($request, $case);
    $email = Mail::sent(PrivateCaseVif::class)->sole();
    if (!$email->hasTo($clientEmail) || User::where('lead_id', $case->id)->exists()) throw new RuntimeException('Wrong recipient or unexpected portal account.');
    echo json_encode(compact('origin', 'staffEmail', 'password', 'reference') + ['caseId' => $case->id, 'sourceId' => $source->id, 'privateUrl' => $email->formUrl], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error).': '.explode(PHP_EOL, $error->getMessage())[0].PHP_EOL);
    exit(1);
}
