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
$recipient = "qa-mzbncj-recipient-{$run}@example.test";
$identifier = "QA-MZBNCJ-{$run}";
$company = "Staging QA Employer {$run}";
$role = 'Synthetic Job Check';
$staff = fn () => User::where('email', $email)->where('role', 'immigration_manager');
$record = fn () => ImmigrationEmployer::where('employer_identifier', $identifier)->where('legal_name', $company);

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($staff, $record, $role, $recipient) {
            User::query()->where('email', $recipient)->where('role', User::ROLE_EMPLOYER)
                ->update(['is_active' => false, 'remember_token' => null]);
            if ($user = $staff()->first()) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            if ($employer = $record()->first()) {
                if (ImmigrationEmployerDocument::where('employer_id', $employer->id)->exists()) {
                    $employer->forceFill(['archived_at' => now()])->saveQuietly();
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
        if ($job->engagements()->exists()
            || ImmigrationEmployerDocument::where('employer_id', $employer->id)->exists()
            || ActivityLog::where('action', 'immigration_employer.engagement_email_sent')
                ->where('properties->employer_id', $employer->id)->exists()) {
            throw new RuntimeException('A document or email was unexpectedly issued.');
        }
        if ($job->documentDrafts()->whereNull('sent_at')->count() !== 2) {
            throw new RuntimeException('Expected independent unsent drafts for both document types.');
        }
        echo "Verified two independent saved drafts. No documents were issued and no email was sent.\n";
        exit;
    }
    if ($mode !== 'setup' || $staff()->withTrashed()->exists() || $record()->exists()
        || ! hash_equals(getenv('MZBNCJ_QA_HASH') ?: '', hash_file('sha256', 'resources/js/components/immigration/EmployerDocumentComposer.jsx'))) {
        throw new RuntimeException('Expected staging revision and a fresh fixture.');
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
            'contact_name' => 'Staging QA Contact', 'contact_email' => "qa-{$identifier}@example.test",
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
