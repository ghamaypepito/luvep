<?php

use App\Http\Controllers\Portal\ImmigrationController;
use App\Models\Assessment;
use App\Models\Lead;
use App\Models\User;
use App\Models\VisaType;
use App\Models\WorkIntake;
use App\Services\EmailAutomationService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
$origin = 'https://luvep.com';
if (realpath(getcwd()) !== '/var/www/epathways-production' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_production') {
    exit(1);
}

$code = "TEJIOD-{$run}";
$email = "qa-tejiod-live-{$run}@example.test";
$prefix = "qa-tejiod-live-{$run}-";
$folder = "work-intakes/{$code}";

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($prefix, $email, $code) {
            Lead::withTrashed()->where('email', 'like', $prefix.'%@example.test')->get()->each(function (Lead $case) {
                $case->documents()->delete();
                $case->forceDeleteQuietly();
            });
            Assessment::where('applicant_email', 'like', $prefix.'%@example.test')->delete();
            WorkIntake::where('intake_id', 'like', $code.'-%')->delete();
            VisaType::where('code', $code)->first()?->forceDeleteQuietly();
            if ($user = User::where('email', $email)->first()) {
                DB::table('sessions')->where('user_id', $user->id)->delete();
                $user->forceDeleteQuietly();
            }
        });
        Storage::disk('local')->deleteDirectory($folder);
        exit;
    }
    if ($mode !== 'setup' || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Services/Immigration/IntakeUploadChecklist.php'))) {
        throw new RuntimeException('Production does not have the reviewed checklist service.');
    }

    $app->instance(EmailAutomationService::class, new class extends EmailAutomationService {
        public function __construct() {}

        public function fire(string $eventKey, Lead $lead, array $context = [], array $attachments = []): bool
        {
            return false;
        }
    });
    $fixture = DB::transaction(function () use ($origin, $email, $prefix, $folder, $code) {
        $password = Str::random(64);
        User::withoutEvents(fn () => User::create(['name' => 'Immigration QA Staff', 'email' => $email,
            'password' => $password, 'role' => 'immigration_manager', 'is_active' => true]));
        $visa = VisaType::create(['code' => $code, 'name' => "Production QA Work Visa {$code}", 'active' => false,
            'checklist_items' => [
                ['key' => 'passport_pdf', 'label' => 'Passport (PDF)', 'category' => 'Identity', 'required' => true],
                ['key' => 'passport_bio_page', 'label' => 'Passport biographical page', 'category' => 'Identity', 'required' => true],
                ['key' => 'sponsor_passport', 'label' => 'Sponsor passport', 'category' => 'Sponsor documents'],
                ['key' => 'cv', 'label' => 'Updated CV', 'category' => 'Employment'],
                ['key' => 'transcript', 'label' => 'Academic transcript', 'category' => 'Education'],
            ]]);
        $cases = [];
        foreach (['Typed', 'Legacy'] as $kind) {
            $applicant = $prefix.strtolower($kind).'@example.test';
            $path = "{$folder}/{$kind}-passport.pdf";
            $otherPath = "{$folder}/{$kind}-other.pdf";
            foreach ([$path, $otherPath] as $file) {
                Storage::disk('local')->put($file, '%PDF-1.4 synthetic document');
            }
            $files = $kind === 'Typed' ? [
                'typed_applicant_passport_pdf' => [$path],
                'typed_applicant_passport_bio_page' => [$otherPath],
                'typed_sponsor_passport_pdf' => [$sponsorPath = "{$folder}/sponsor/Passport.pdf"],
                'typed_family_cv' => [$familyPath = "{$folder}/family/CV.pdf"],
            ] : ['passport' => [$path, $otherPath]];
            if ($kind === 'Typed') {
                foreach ([$sponsorPath, $familyPath] as $file) {
                    Storage::disk('local')->put($file, '%PDF-1.4 synthetic document');
                }
            }
            $intake = WorkIntake::create(['intake_id' => "{$code}-{$kind}", 'first_name' => $kind, 'family_name' => 'Upload Example',
                'email' => $applicant, 'dob' => '1992-01-05', 'status' => 'Submitted', 'document_files' => $files]);
            $assessment = Assessment::create(['visa_type_id' => $visa->id, 'intakeable_type' => WorkIntake::class,
                'intakeable_id' => $intake->id, 'applicant_first_name' => $kind, 'applicant_last_name' => 'Upload Example',
                'applicant_email' => $applicant, 'status' => 'submitted']);
            $post = Request::create('/', 'POST', ['intake_type' => 'work', 'intake_id' => $intake->id]);
            app(ImmigrationController::class)->convertAssessmentToCase($post, $assessment->id);
            $case = Lead::where('assessment_id', $assessment->id)->sole();
            if ($kind === 'Typed') {
                foreach (['passport_pdf' => $path, 'passport_bio_page' => $otherPath, 'sponsor_passport' => $sponsorPath, 'typed_family_cv' => $familyPath] as $key => $expectedPath) {
                    if ($case->documents()->where('checklist_key', $key)->where('file_path', $expectedPath)->count() !== 1) {
                        throw new RuntimeException("Unexpected checklist mapping for {$key}.");
                    }
                }
            } else {
                Artisan::call('case:repair-assessment-checklist', ['--case' => (string) $case->id, '--apply' => true]);
                if ($case->documents()->where('checklist_key', 'passport')->count() !== 2) {
                    throw new RuntimeException('Ambiguous legacy documents must remain available for review.');
                }
            }
            $cases[strtolower($kind)] = $case->id;
        }

        return compact('origin', 'email', 'password', 'cases', 'code');
    });
    echo json_encode($fixture, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Production fixture error ('.$error::class. ':'. $error->getLine().').'.PHP_EOL);
    exit(1);
}
