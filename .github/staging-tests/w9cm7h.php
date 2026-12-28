<?php

use App\Models\{Lead, LeadDocument, User, VisaType};
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\{DB, Storage};
use Illuminate\Support\Str;

$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
$origin = 'https://staging.epathways.co.nz';
if (realpath(getcwd()) !== '/var/www/epathways-staging' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging') {
    exit(1);
}

$code = "W9CM7H-{$run}";
$staffEmail = "qa-w9cm7h-staff-{$run}@example.test";
$clientEmail = "qa-w9cm7h-client-{$run}@example.test";
$folder = "qa-w9cm7h-{$run}";

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($code, $staffEmail, $clientEmail) {
            $case = Lead::withTrashed()->where('email', $clientEmail)->first();
            if ($case) {
                $case->documents()->delete();
                $case->forceDeleteQuietly();
            }
            VisaType::where('code', $code)->first()?->forceDeleteQuietly();
            if ($staff = User::where('email', $staffEmail)->first()) {
                DB::table('sessions')->where('user_id', $staff->id)->delete();
                $staff->forceDeleteQuietly();
            }
        });
        Storage::disk('local')->deleteDirectory($folder);
        exit;
    }
    if ($mode !== 'setup' || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Services/Immigration/IntakeUploadChecklist.php'))) {
        throw new RuntimeException('Wrong staging release.');
    }

    $fixture = DB::transaction(function () use ($code, $staffEmail, $clientEmail, $folder, $origin) {
        $password = Str::random(64);
        $staff = User::withoutEvents(fn () => User::create([
            'name' => 'Immigration QA Reviewer', 'email' => $staffEmail,
            'password' => $password, 'role' => 'admin', 'is_active' => true,
        ]));
        $visa = VisaType::create(['code' => $code, 'name' => "QA Document Reassignment {$code}", 'active' => false,
            'checklist_items' => [
                ['key' => 'passport_pdf', 'label' => 'Passport (PDF)', 'category' => 'Identity', 'required' => true],
                ['key' => 'passport_bio_page', 'label' => 'Passport biographical page', 'category' => 'Identity', 'required' => true],
                ['key' => 'transcript', 'label' => 'Academic transcript', 'category' => 'Education', 'required' => true],
                ['key' => 'education_certs', 'label' => 'Education certificates', 'category' => 'Education', 'required' => true],
                ['key' => 'cv', 'label' => 'Updated CV', 'category' => 'Employment'],
            ],
        ]);
        $case = Lead::withoutEvents(fn () => Lead::create([
            'lead_id' => Lead::generateLeadId(), 'first_name' => 'Reassignment QA', 'last_name' => 'Example',
            'email' => $clientEmail, 'is_immigration_case' => true, 'inz_visa_type' => $visa->name,
        ]));
        foreach ([
            ['passport_pdf', 'Academic transcript.pdf', LeadDocument::STATUS_APPROVED],
            ['passport_bio_page', 'Education certificates.pdf', LeadDocument::STATUS_UNDER_REVIEW],
            [null, 'CV.pdf', LeadDocument::STATUS_SUBMITTED],
        ] as $index => [$checklist, $name, $verdict]) {
            $path = "{$folder}/fixture-{$index}.pdf";
            $disk = Storage::disk('local');
            $disk->put($path, "%PDF-1.4 synthetic QA file {$index}");
            // The SSH fixture and PHP web process share the staging storage group.
            chmod($disk->path($folder), 02770);
            chmod($disk->path($path), 0660);
            $case->documents()->create([
                'original_name' => $name, 'file_path' => $path, 'mime' => 'application/pdf',
                'checklist_key' => $checklist, 'source' => LeadDocument::SOURCE_UPLOAD,
                'status' => $verdict, 'reviewed_by' => $staff->id, 'reviewed_at' => now(),
                'note' => 'Synthetic review note',
            ]);
        }
        return compact('origin', 'staffEmail', 'password') + ['caseId' => $case->id];
    });
    echo json_encode($fixture, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging fixture error: '.$error::class.' at line '.$error->getLine().PHP_EOL);
    exit(1);
}
