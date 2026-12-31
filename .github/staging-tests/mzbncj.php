<?php

use App\Http\Controllers\Portal\ImmigrationEmployerController;
use App\Models\{ActivityLog, CaseInvoiceDraft, ImmigrationEmployer, ImmigrationEmployerDocument, ImmigrationJobCheck, Lead, User, VisaType};
use App\Services\Immigration\EmployerEngagementDocuments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Mail, Storage};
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
$caseEmail = "qa-mzbncj-case-{$run}@example.test";
$identifier = "QA-MZBNCJ-{$run}";
$company = "Staging QA Employer {$run}";
$role = 'Synthetic Job Check';
$staff = fn () => User::where('email', $email)->where('role', User::ROLE_ADMIN);
$record = fn () => ImmigrationEmployer::where('employer_identifier', $identifier)->where('legal_name', $company);

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($staff, $record, $role, $recipient, $caseEmail, $identifier) {
            foreach (Lead::withTrashed()->where('email', $caseEmail)->get() as $case) {
                CaseInvoiceDraft::where('lead_id', $case->id)->delete();
                $case->forceDeleteQuietly();
            }
            VisaType::withTrashed()->where('code', $identifier)->first()?->forceDeleteQuietly();
            foreach ([$staff()->first(), User::where('email', $recipient)->where('role', User::ROLE_EMPLOYER)->first()] as $user) {
                if (! $user) continue;
                ActivityLog::where('user_id', $user->id)->delete();
                DB::table('sessions')->where('user_id', $user->id)->delete();
                $user->forceDeleteQuietly();
            }
            if ($employer = $record()->first()) {
                foreach (ImmigrationEmployerDocument::where('employer_id', $employer->id)->get() as $document) {
                    if (! Storage::disk(EmployerEngagementDocuments::DISK)->delete($document->storage_path)) {
                        throw new RuntimeException('Failed to remove a synthetic PDF.');
                    }
                    $document->deleteQuietly();
                }
                $employer->jobChecks()->where('role_title', $role)->delete();
                $employer->deleteQuietly();
            }
        });
        echo "Removed the synthetic Employer and Case staging records.\n";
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
        config(['mail.default' => 'array']);
        $mail = Mail::mailer('array')->getSymfonyTransport();
        $controller = app(ImmigrationEmployerController::class);
        $actor = $staff()->sole();
        Auth::setUser($actor);
        foreach (['engagement' => 2, 'invoice' => 1] as $kind => $attachmentCount) {
            $draft = $job->documentDrafts()->where('kind', $kind)->sole();
            $review = Request::create('/', 'GET', ['revision' => $draft->revision]);
            $review->setUserResolver(fn () => $actor);
            $token = $controller->reviewComposerEmail($review, $kind, (string) $job->id)->getData(true)['token'];
            $send = Request::create('/', 'POST', ['token' => $token]);
            $send->setUserResolver(fn () => $actor);
            $controller->sendComposerEmail($send, $kind, (string) $job->id, app(EmployerEngagementDocuments::class));
            $message = $mail->messages()->last()->getOriginalMessage();
            if ($message->getTo()[0]->getAddress() !== $recipient || count($message->getAttachments()) !== $attachmentCount) {
                throw new RuntimeException('The captured message had the wrong recipient or attachment count.');
            }
            foreach ($message->getAttachments() as $attachment) {
                if (! str_starts_with($attachment->getBody(), '%PDF-')) throw new RuntimeException('Expected a PDF attachment.');
            }
        }
        if ($mail->messages()->count() !== 2) throw new RuntimeException('Expected two explicitly sent messages.');
        echo "Verified two explicit sends to the staging capture mailbox, with the correct test recipient and PDF attachments.\n";
        exit;
    }
    if ($mode !== 'setup' || $staff()->withTrashed()->exists() || $record()->exists()
        || ! hash_equals(getenv('MZBNCJ_QA_HASH') ?: '', hash_file('sha256', 'resources/js/components/immigration/EmployerDocumentComposer.jsx'))) {
        throw new RuntimeException('Expected staging revision and a fresh fixture.');
    }

    $fixture = DB::transaction(function () use ($origin, $email, $identifier, $company, $role, $recipient, $caseEmail) {
        $password = Str::random(48);
        $actor = User::createQuietly([
            'name' => 'Staging QA Adviser', 'email' => $email, 'password' => $password, 'role' => User::ROLE_ADMIN,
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
        $visa = VisaType::create([
            'code' => $identifier, 'name' => "QA Work Visa {$identifier}", 'active' => false,
            'professional_fees' => 1800, 'inz_application_fee' => 1630,
        ]);
        $case = Lead::withoutEvents(fn () => Lead::create([
            'lead_id' => Lead::generateLeadId(), 'first_name' => 'Employer comparison QA', 'last_name' => $identifier,
            'email' => $caseEmail, 'is_immigration_case' => true, 'inz_visa_type' => $visa->name,
        ]));
        $case->forceFill(['principal_fee_override' => 1800, 'principal_disbursement_override' => 1630])->saveQuietly();
        return compact('origin', 'email', 'password', 'company', 'role', 'recipient', 'caseEmail', 'identifier')
            + ['jobId' => $job->id, 'adviser' => $actor->id, 'caseId' => $case->id, 'caseRef' => $case->lead_id];
    });
    echo json_encode($fixture, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, "Staging Employer fixture failed ({$mode}): ".$error::class."\n");
    exit(1);
}
