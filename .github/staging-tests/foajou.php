<?php

use App\Models\{Assessment, FamilyIntake, Lead, LeadDocument, User, VisaType};
use App\Notifications\ClientUpdatedAssessment;
use App\Services\Immigration\CaseAssessmentDraft;
use Illuminate\Support\Facades\{DB, Storage};
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('PARTNER_QA_RUN');
$mode = getenv('PARTNER_QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}

$email = "qa-foajou-applicant-{$run}@example.test";
$staffEmail = "qa-foajou-manager-{$run}@example.test";
$name = 'Partner Assessment QA';
$qaVisaCode = 'QAFO-'.$run;
$case = fn () => Lead::where('email', $email)->where('first_name', 'Partner')->where('last_name', 'Assessment QA');

try {
    if ($mode === 'cleanup') {
        $paths = DB::transaction(function () use ($case, $email, $staffEmail, $qaVisaCode) {
            $paths = [];
            if ($lead = $case()->first()) {
                $assessment = Assessment::find($lead->assessment_id);
                $intake = $assessment?->intakeable;
                $pathPrefix = "lead-documents/{$lead->id}/vif-";
                $paths = LeadDocument::where('lead_id', $lead->id)->where('source_variant', 'vif')
                    ->where('file_path', 'like', $pathPrefix.'%')->pluck('file_path')->all();
                LeadDocument::where('lead_id', $lead->id)->where('source_variant', 'vif')->whereIn('file_path', $paths)->delete();
                DB::table('notifications')->where('type', ClientUpdatedAssessment::class)
                    ->where('data->lead_id', $lead->lead_id)->delete();
                if ($intake instanceof FamilyIntake && $intake->email === $email && $assessment->applicant_email === $email) {
                    $lead->forceFill(['assessment_id' => null])->saveQuietly();
                    $assessment->deleteQuietly();
                    $intake->deleteQuietly();
                }
                $lead->deleteQuietly();
            }

            foreach (User::whereIn('email', [$email, $staffEmail])->whereIn('role', ['lead', 'immigration_manager'])->get() as $account) {
                $account->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $account->id)->delete();
            }

            $temporaryVisa = VisaType::where('code', $qaVisaCode)->where('active', false)->first();
            if ($temporaryVisa && ! Assessment::where('visa_type_id', $temporaryVisa->id)->exists()) {
                $temporaryVisa->forceDeleteQuietly();
            }

            return $paths;
        });
        Storage::disk('local')->delete($paths);
        echo "Synthetic case archived, test assessment and VIF cleared, and temporary accounts disabled.\n";
        exit;
    }
    if (! hash_equals(getenv('PARTNER_QA_HASH') ?: '', hash_file('sha256', 'app/Http/Controllers/LeadPortalController.php'))) {
        throw new RuntimeException('Expected staging assessment build');
    }
    $visa = VisaType::where('name', CaseAssessmentDraft::PARTNER_WORKER_VISA)->first();

    if ($mode === 'verify') {
        if (! $visa) {
            throw new RuntimeException('Expected the visa catalogue entry for this synthetic case');
        }
        $lead = $case()->sole();
        $assessment = Assessment::findOrFail($lead->assessment_id);
        $intake = $assessment->intakeable;
        $checks = [
            'family intake' => $intake instanceof FamilyIntake,
            'visa type on assessment' => (int) $assessment->visa_type_id === (int) $visa->id,
            'visa type on case' => $lead->inz_visa_type === $visa->name,
            'applicant ownership' => $intake?->email === $email,
            'partner applicant type' => $intake?->applying_as === 'Partner',
            'visa type on intake' => $intake?->visa_type === $visa->name,
            'persisted answer' => $intake?->partner_living_together === 'Yes',
            'single intake' => FamilyIntake::where('email', $email)->count() === 1,
        ];
        if ($failed = array_keys(array_filter($checks, fn ($value) => ! $value))) {
            fwrite(STDERR, 'Staging record checks failed: '.implode(', ', $failed).".\n");
            exit(1);
        }
        $doc = LeadDocument::where('lead_id', $lead->id)->where('source_variant', 'vif')->sole();
        if (! str_starts_with((string) $doc->file_path, "lead-documents/{$lead->id}/vif-") || $doc->size <= 0) {
            fwrite(STDERR, "The generated VIF has no valid document metadata.\n");
            exit(1);
        }
        echo "Staging confirmed the original visa type, one linked partnership assessment, the saved answer and the generated VIF.\n";
        exit;
    }

    if ($mode !== 'setup' || User::withTrashed()->whereIn('email', [$email, $staffEmail])->exists()
        || Lead::withTrashed()->where('email', $email)->exists()) {
        throw new RuntimeException('Unexpected fixture identity');
    }
    $password = Str::random(56);
    $staffPassword = Str::random(56);
    if (! $visa) {
        // Only the synthetic case needs this catalogue entry on the staging copy.
        $visa = VisaType::createQuietly([
            'code' => $qaVisaCode, 'name' => CaseAssessmentDraft::PARTNER_WORKER_VISA,
            'category' => 'Work', 'active' => false,
        ]);
        fwrite(STDERR, "Using a temporary inactive visa catalogue entry for the synthetic staging case.\n");
    }
    $caseId = DB::transaction(function () use ($email, $staffEmail, $password, $staffPassword, $visa) {
        $lead = Lead::withoutEvents(fn () => Lead::create([
            'first_name' => 'Partner', 'last_name' => 'Assessment QA', 'email' => $email,
            'is_immigration_case' => true, 'inz_visa_type' => $visa->name, 'portal_invitation_status' => 'accepted',
            'document_checklist' => [['key' => 'svf', 'label' => 'Visa Information Form', 'required' => true]],
        ]));
        User::withoutEvents(fn () => User::create([
            'name' => 'Partner Assessment QA', 'email' => $email, 'password' => $password,
            'role' => 'lead', 'lead_id' => $lead->id, 'is_active' => true,
        ]));
        User::withoutEvents(fn () => User::create([
            'name' => 'Immigration Staging QA', 'email' => $staffEmail, 'password' => $staffPassword,
            'role' => 'immigration_manager', 'is_active' => true,
        ]));
        return $lead->id;
    });
    echo json_encode(compact('origin', 'caseId', 'name', 'email', 'password', 'staffEmail', 'staffPassword'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, "Staging partner assessment check failed ($mode): ".$error::class."\n");
    exit(1);
}
