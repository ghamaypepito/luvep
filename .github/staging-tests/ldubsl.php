<?php

use App\Models\{Assessment, FamilyIntake, Lead, LeadDocument, User, VisaType, WorkIntake};
use App\Notifications\ClientUpdatedAssessment;
use App\Services\Immigration\CaseAssessmentDraft;
use App\Support\IntakeVisaTypeMap;
use Illuminate\Support\Facades\{DB, Storage};
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('VIF_QA_RUN');
$mode = getenv('VIF_QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}

$marker = 'qa-ldubsl-'.$run;
$routeEmail = $marker.'-route@example.test';
$clientEmail = $marker.'-client@example.test';
$staffEmail = $marker.'-staff@example.test';
$emails = [$routeEmail, $clientEmail, $staffEmail];
$visaName = 'Partner of a New Zealander Resident Visa';
$visaCode = 'QAR-'.$run;
$cases = fn () => Lead::whereIn('email', [$routeEmail, $clientEmail])->where('last_name', 'VIF QA');

try {
    if ($mode === 'cleanup') {
        $paths = DB::transaction(function () use ($cases, $emails, $visaCode) {
            $paths = [];
            foreach ($cases()->get() as $case) {
                $docs = LeadDocument::where('lead_id', $case->id)->where('source_variant', 'vif')
                    ->where('file_path', 'like', "lead-documents/{$case->id}/vif-%");
                $paths = array_merge($paths, $docs->pluck('file_path')->all());
                $docs->delete();
                DB::table('notifications')->where('type', ClientUpdatedAssessment::class)
                    ->where('data->lead_id', $case->lead_id)->delete();
                $case->forceFill(['assessment_id' => null])->saveQuietly();
                foreach (Assessment::where('applicant_email', $case->email)->get() as $assessment) {
                    $intake = $assessment->intakeable;
                    if (($intake instanceof FamilyIntake || $intake instanceof WorkIntake) && $intake->email === $case->email) {
                        $assessment->deleteQuietly();
                        $intake->deleteQuietly();
                    }
                }
                $case->deleteQuietly();
            }
            foreach (User::whereIn('email', $emails)->whereIn('role', ['lead', 'immigration_manager'])->get() as $account) {
                $account->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $account->id)->delete();
            }
            VisaType::where('code', $visaCode)->where('active', false)->first()?->forceDeleteQuietly();
            return $paths;
        });
        Storage::disk('local')->delete($paths);
        echo "Synthetic records archived or cleared and staging accounts disabled.\n";
        exit;
    }

    if (! hash_equals(getenv('VIF_QA_HASH') ?: '', hash_file('sha256', 'app/Http/Controllers/LeadPortalController.php'))) {
        throw new RuntimeException('Expected deployed VIF build');
    }
    if ($mode === 'verify') {
        $lead = $cases()->where('email', $clientEmail)->sole();
        $assessment = Assessment::findOrFail($lead->assessment_id);
        $doc = LeadDocument::where('lead_id', $lead->id)->where('source_variant', 'vif')->sole();
        $checks = [
            'family intake' => $assessment->intakeable instanceof FamilyIntake,
            'submitted assessment' => $assessment->status === 'submitted',
            'submitted intake' => $assessment->intakeable->status === 'Submitted',
            'saved partnership answer' => $assessment->intakeable->partner_living_together === 'Yes',
            'adviser approval gate' => $doc->status === LeadDocument::STATUS_CHECKED,
            'generated VIF metadata' => $doc->size > 0 && str_starts_with($doc->file_path, "lead-documents/{$lead->id}/vif-"),
        ];
        if ($failed = array_keys(array_filter($checks, fn ($passed) => ! $passed))) {
            fwrite(STDERR, 'Unexpected staging state: '.implode(', ', $failed).".\n");
            exit(1);
        }
        echo "Verified submitted family assessment, saved answer, and VIF awaiting adviser approval.\n";
        exit;
    }

    if ($mode !== 'setup' || Lead::withTrashed()->whereIn('email', $emails)->exists()
        || User::withTrashed()->whereIn('email', $emails)->exists()) {
        throw new RuntimeException('Unexpected fixture identity');
    }
    $password = Str::random(56);
    $staffPassword = Str::random(56);
    [$routeId, $caseId] = DB::transaction(function () use ($routeEmail, $clientEmail, $staffEmail, $password, $staffPassword, $visaName, $visaCode, $marker) {
        $visa = VisaType::where('name', $visaName)->first()
            ?? VisaType::createQuietly(['code' => $visaCode, 'name' => $visaName, 'category' => 'Work', 'active' => false]);
        $makeCase = function ($first, $email) use ($visa, $password) {
            $lead = Lead::createQuietly([
                'first_name' => $first, 'last_name' => 'VIF QA', 'email' => $email, 'dob' => '1993-06-11',
                'is_immigration_case' => true, 'inz_visa_type' => $visa->name, 'portal_invitation_status' => 'accepted',
                'document_checklist' => [['key' => 'svf', 'label' => 'Visa Information Form', 'category' => 'Immigration Team', 'required' => true]],
            ]);
            User::createQuietly(['name' => $first.' VIF QA', 'email' => $email, 'password' => $password,
                'role' => 'lead', 'lead_id' => $lead->id, 'is_active' => true]);
            return $lead;
        };
        $routing = $makeCase('Routing', $routeEmail);
        $client = $makeCase('Submission', $clientEmail);
        $work = WorkIntake::createQuietly([
            'intake_id' => $marker.'-work', 'first_name' => $routing->first_name, 'family_name' => $routing->last_name,
            'email' => $routeEmail, 'dob' => '1993-06-11', 'status' => 'Submitted',
        ]);
        Assessment::createForIntake($work, IntakeVisaTypeMap::resolve(WorkIntake::class) ?? $visa);
        app(CaseAssessmentDraft::class)->create($client, $visa, FamilyIntake::class)->intakeable->updateQuietly(['applying_as' => 'Partner', 'visa_type' => $visa->name]);
        User::createQuietly(['name' => 'Immigration Staging QA', 'email' => $staffEmail, 'password' => $staffPassword,
            'role' => 'immigration_manager', 'is_active' => true]);

        return [$routing->id, $client->id];
    });
    echo json_encode(compact('origin', 'routeId', 'caseId', 'routeEmail', 'clientEmail', 'password', 'staffEmail', 'staffPassword'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, "Staging VIF fixture failed ($mode): ".$error::class."\n");
    exit(1);
}
