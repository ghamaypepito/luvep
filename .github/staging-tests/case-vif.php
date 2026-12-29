<?php

use App\Http\Controllers\Immigration\CaseVifController;
use App\Mail\PrivateCaseVif;
use App\Models\{ActivityLog, Assessment, CaseDependent, CaseVifLink, Lead, StudentIntake, User, VisaType};
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Mail};
use Illuminate\Support\Str;

$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
$origin = 'https://luvep.com';
if (realpath(getcwd()) !== '/var/www/epathways-production' || !preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_production') exit(1);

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
            ActivityLog::where('user_id', $staff->id)->delete();
            $staff->forceDeleteQuietly();
        });
        echo "Disposable VIFs, case, and test login cleaned up.\n";
        exit;
    }
    if (!hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Http/Controllers/Immigration/CaseVifController.php'))) throw new RuntimeException('Wrong production revision.');
    if ($mode === 'verify') {
        $case = Lead::where('email', $clientEmail)->sole();
        $principalVisa = VisaType::where('code', $codes[0])->sole();
        $dependent = CaseDependent::where('lead_id', $case->id)->sole();
        $links = CaseVifLink::where('lead_id', $case->id)->get();
        $private = $links->whereNull('dependent_id')->sole();
        $manual = $links->where('dependent_id', $dependent->id)->sole();
        $source = StudentIntake::where('email', $clientEmail)->where('intake_id', $reference)->sole();
        $privateSource = StudentIntake::where('email', $clientEmail)->findOrFail($private->source_id);
        if ($links->count() !== 2 || !$private->submitted_at || !$private->sent_at || $privateSource->status !== 'Submitted'
            || $private->visa_type_id !== $principalVisa->id || !$manual->submitted_at || $manual->visa_type_id !== $dependent->visa_type_id
            || $manual->source_id !== $source->id || User::where('lead_id', $case->id)->exists()) {
            throw new RuntimeException('The submitted forms did not match the expected applicant, visa, and account state.');
        }
        echo "Confirmed two distinct form links, the correct applicant and visa for each, and no applicant portal account.\n";
        exit;
    }
    if ($mode !== 'setup') throw new RuntimeException('Unknown verification phase.');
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
