<?php

use App\Models\{ActivityLog, ImmigrationEmployer, ImmigrationEmployerDocument, ImmigrationJobCheck, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('MZBNCJ_QA_RUN');
$mode = getenv('MZBNCJ_QA_MODE');
if (rtrim((string) config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}
$email = "qa-mzbncj-{$run}@example.test";
$recipient = trim((string) getenv('MZBNCJ_QA_EMAIL'));
$identifier = "QA-MZBNCJ-{$run}";
$company = "Staging QA Employer {$run}";
$role = 'Synthetic Job Check';
$staff = fn () => User::where('email', $email)->where('role', 'immigration_manager');
$record = fn () => ImmigrationEmployer::where('employer_identifier', $identifier)->where('legal_name', $company);

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($staff, $record, $role, $run) {
            if ($user = $staff()->first()) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            if ($employer = $record()->first()) {
                $drafts = $employer->jobChecks()->first()?->documentDrafts()->whereNotNull('sent_at')->pluck('kind')->all() ?? [];
                echo 'Confirmed sent drafts before cleanup: '.implode(', ', $drafts).PHP_EOL;
                $employer->portalAccount()->where('role', User::ROLE_EMPLOYER)->update([
                    'is_active' => false, 'remember_token' => null, 'email' => "retired-mzbncj-{$run}@example.test",
                ]);
                if (ImmigrationEmployerDocument::where('employer_id', $employer->id)->exists()) {
                    $employer->forceFill(['archived_at' => now(), 'contact_email' => null])->saveQuietly();
                } else {
                    $employer->jobChecks()->where('role_title', $role)->delete();
                    $employer->delete();
                }
            }
        });
        echo "Retired the synthetic staging fixture and disabled the QA account.\n";
        exit;
    }
    if ($mode === 'verify') {
        $employer = $record()->sole();
        $job = $employer->jobChecks()->sole();
        $drafts = $job->documentDrafts()->whereNotNull('sent_at')->get()->keyBy('kind');
        $pack = $job->engagements()->first();
        if ($drafts->count() !== 2 || !$pack?->agreement_document_id || $pack->invoice_document_id
            || !$drafts->get('invoice')?->invoice_document_id
            || ActivityLog::where('action', 'immigration_employer.composer_email_sent')
                ->where('properties->job_check_id', $job->id)->count() !== 2) {
            throw new RuntimeException('Expected one sent engagement and one separate sent invoice.');
        }
        $service = app(\App\Services\Immigration\EmployerEngagementDocuments::class);
        foreach ([$pack->agreement_document_id, $drafts['invoice']->invoice_document_id] as $documentId) {
            $file = ImmigrationEmployerDocument::findOrFail($documentId);
            $bytes = $service->bytes($documentId);
            if (!str_starts_with($bytes, '%PDF-')) {
                throw new RuntimeException('Expected valid PDF bytes.');
            }
            echo 'Provider accepted PDF '.$file->original_name.' SHA256 '.hash('sha256', $bytes).PHP_EOL;
        }
        exit;
    }
    if ($mode !== 'setup' || $staff()->withTrashed()->exists() || $record()->exists()
        || ! hash_equals(getenv('MZBNCJ_QA_HASH') ?: '', hash_file('sha256', 'resources/js/components/immigration/EmployerDocumentComposer.jsx'))) {
        throw new RuntimeException('Expected staging revision and a fresh fixture.');
    }

    $mailer = config('mail.mailers.'.config('mail.default'), []);
    $host = strtolower((string) (parse_url((string) ($mailer['url'] ?? ''), PHP_URL_HOST) ?: ($mailer['host'] ?? '')));
    if (($mailer['transport'] ?? null) !== 'smtp' || in_array($host, ['', 'localhost', '127.0.0.1', '::1'], true)) {
        echo '';
        fwrite(STDERR, "Staging does not use an external SMTP provider.\n");
        exit(1);
    }
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Missing approved test address.');
    }
    if (User::withTrashed()->whereRaw('LOWER(email) = ?', [strtolower($recipient)])->exists()) {
        fwrite(STDERR, "The test address already belongs to a staging account. No account was modified.\n");
        exit(1);
    }

    $fixture = DB::transaction(function () use ($origin, $email, $identifier, $company, $role, $recipient) {
        $password = Str::random(48);
        $actor = User::createQuietly([
            'name' => 'Staging QA Adviser', 'email' => $email, 'password' => $password, 'role' => 'immigration_manager',
            'is_active' => true, 'iaa_licence_number' => 'STAGING-QA', 'iaa_licence_type' => 'full',
            'iaa_licence_expiry' => now()->addWeek()->toDateString(),
        ]);
        $employer = ImmigrationEmployer::createQuietly([
            'legal_name' => $company, 'employer_identifier' => $identifier, 'stage' => 'for_assessment',
            'contact_name' => 'Staging QA Contact', 'contact_email' => $recipient,
        ]);
        $employer->portalAccount()->createQuietly([
            'name' => 'Staging QA recipient', 'email' => $recipient, 'password' => Str::random(48),
            'role' => User::ROLE_EMPLOYER, 'is_active' => true,
        ]);
        $job = ImmigrationJobCheck::createQuietly([
            'employer_id' => $employer->id, 'assigned_to' => $actor->id, 'created_by' => $actor->id,
            'role_title' => $role, 'stage' => 'intake', 'details' => [],
            'engagement_pricing' => [
                'professional_fee_cents' => 80000, 'inz_fee_cents' => 73500, 'advertising_fee_cents' => 18000, 'include_gst' => true,
            ],
        ]);
        return compact('origin', 'email', 'password', 'company', 'role', 'recipient') + ['jobId' => $job->id, 'adviser' => $actor->id];
    });
    echo json_encode($fixture, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, "Staging Employer fixture failed ({$mode}): ".$error::class."\n");
    exit(1);
}
