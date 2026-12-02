<?php

use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use App\Models\VisaApplication;
use App\Models\VisaType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$origin = 'https://staging.epathways.co.nz';
$run = getenv('STAGE_FIXTURE_RUN');
$mode = getenv('STAGE_FIXTURE_MODE');
if (rtrim((string) config('app.url'), '/') !== $origin || ! preg_match('/^\d+-\d+$/', $run ?: '')) {
    exit(1);
}

$email = "qa-wpi0ax-manager-{$run}@example.test";
$clientEmail = "qa-wpi0ax-client-{$run}@example.test";
$visaCode = "qa-wpi0ax-{$run}";
$firstType = "Staging QA First Visa {$run}";
$visaName = "Staging QA Second Visa {$run}";
$firstPhone = '+64 212345671';
$updatedPhone = '+64 212345672';
$documentName = "Visa 1 QA document {$run}.pdf";
$cases = fn () => Lead::where('email', $clientEmail)->where('first_name', 'Staging QA')->where('last_name', $run);

try {
    if ($mode === 'setup') {
        $fixture = DB::transaction(function () use ($origin, $email, $clientEmail, $run, $visaCode, $firstType, $visaName, $firstPhone, $documentName, $cases) {
            if ($cases()->withTrashed()->exists() || User::withTrashed()->where('email', $email)->exists()
                || VisaType::withTrashed()->where('code', $visaCode)->exists()) {
                throw new RuntimeException('Fixture already exists.');
            }
            $password = Str::random(48);
            User::createQuietly(['name' => 'Staging QA Immigration Manager', 'email' => $email, 'password' => $password,
                'role' => 'immigration_manager', 'is_active' => true]);
            $lead = Lead::createQuietly([
                'first_name' => 'Staging QA', 'last_name' => $run, 'email' => $clientEmail, 'phone' => $firstPhone,
                'lead_id' => Lead::generateLeadId(), 'tracking_code' => Lead::generateTrackingCode(),
                'is_immigration_case' => true, 'immigration_stage' => 'Visa Lodged', 'inz_visa_type' => $firstType, 'inz_lodged_at' => now()->subDays(5),
            ]);
            $visa = VisaType::create(['name' => $visaName, 'code' => $visaCode, 'active' => true]);
            LeadDocument::createQuietly(['lead_id' => $lead->id, 'checklist_key' => 'qa.original_evidence', 'original_name' => $documentName,
                'file_path' => "synthetic-qa/{$run}/metadata-only.pdf", 'source' => LeadDocument::SOURCE_GENERATED, 'status' => LeadDocument::STATUS_SUBMITTED]);
            return compact('origin', 'email', 'password', 'visaName') + ['leadId' => $lead->id];
        });
        echo json_encode($fixture, JSON_THROW_ON_ERROR);
    } elseif ($mode === 'verify') {
        $first = $cases()->where('inz_visa_type', $firstType)->sole();
        $second = $cases()->where('inz_visa_type', $visaName)->sole();
        $applications = VisaApplication::where('root_lead_id', $first->id)->orderBy('sequence')->get();
        if ($cases()->count() !== 2 || $applications->pluck('lead_id')->map(fn ($id) => (int) $id)->all() !== [$first->id, $second->id]
            || $applications->pluck('sequence')->all() !== [1, 2]
            || $applications->contains(fn ($item) => $item->status !== VisaApplication::STATUS_ACTIVE || $item->closed_at !== null)
            || $first->immigration_stage !== 'Visa Lodged' || ! $first->inz_lodged_at
            || $second->immigration_stage !== 'For Assessment' || $second->inz_lodged_at !== null
            || $first->phone !== $updatedPhone || $second->phone !== $firstPhone
            || ! LeadDocument::where('lead_id', $first->id)->where('original_name', $documentName)->exists()
            || LeadDocument::where('lead_id', $second->id)->exists()) {
            throw new RuntimeException('Visa application isolation check failed.');
        }
        echo "PASS: two active linked visa applications, separate stages, independent edit, and isolated document records.\n";
    } elseif ($mode === 'cleanup') {
        DB::transaction(function () use ($email, $visaCode, $cases) {
            User::where('email', $email)->first()?->forceFill([
                'is_active' => false, 'remember_token' => null, 'password' => Str::random(56),
            ])->saveQuietly();
            $fixtureCases = $cases()->get();
            $ids = $fixtureCases->modelKeys();
            LeadDocument::whereIn('lead_id', $ids)->delete();
            VisaApplication::whereIn('lead_id', $ids)->delete();
            foreach ($fixtureCases as $lead) {
                $lead->deleteQuietly();
            }
            VisaType::where('code', $visaCode)->delete();
        });
        echo "Removed the synthetic cases and visa type from active staging and disabled the QA account.\n";
    } else {
        exit(1);
    }
} catch (Throwable $error) {
    fwrite(STDERR, "Staging visa verification {$mode} failed (".get_class($error).").\n");
    exit(1);
}
