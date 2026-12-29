<?php

use App\Models\{ActivityLog, FinanceReceivable, Lead, MessageLog, User, VisaType};
use App\Services\Immigration\EngagementPackWorkflow;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\{Auth, DB, Mail, Storage};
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

$code = "CAW4L1-{$run}";
$staffEmail = "qa-caw4l1-live-staff-{$run}@example.test";
$adviserEmail = "qa-caw4l1-live-adviser-{$run}@example.test";
$clientEmail = "qa-caw4l1-live-client-{$run}@example.test";
$removeEmail = "qa-caw4l1-live-remove-{$run}@example.test";
$require = function ($condition, string $message) {
    if (! $condition) {
        throw new RuntimeException($message);
    }
};

try {
    if ($mode === 'cleanup') {
        foreach (Lead::withTrashed()->whereIn('email', [$clientEmail, $removeEmail])->get() as $case) {
            foreach (FinanceReceivable::where('lead_id', $case->id)->get() as $row) {
                $row->invoiceReplacements()->delete();
                $row->payments()->delete();
                $row->delete();
            }
            $disk = Storage::disk('local');
            foreach ($case->documents as $document) {
                $disk->delete($document->file_path);
                $document->deleteQuietly();
            }
            MessageLog::where('recipient_type', 'lead')->where('recipient_id', $case->id)->delete();
            $case->forceDeleteQuietly();
        }
        VisaType::where('code', $code)->first()?->forceDeleteQuietly();
        User::whereIn('email', [$staffEmail, $adviserEmail])->get()->each(function (User $user) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
            ActivityLog::where('user_id', $user->id)->delete();
            $user->forceDeleteQuietly();
        });
        exit;
    }
    $require(hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Services/Immigration/EngagementPackWorkflow.php')), 'Wrong production revision.');
    $require(hash_equals((string) getenv('QA_REMOVE_HASH'), hash_file('sha256', 'app/Services/Immigration/RemoveCaseInvoice.php')), 'Wrong production removal revision.');
    if ($mode === 'verify-void') {
        $case = Lead::where('email', $removeEmail)->sole();
        $voided = $case->documents()->whereNotNull('notes->invoice_voided_from_immigration_at')->sole();
        $ledger = $voided->receivable()->sole();
        $require($ledger->status === 'void' && Storage::disk('local')->exists($voided->file_path), 'Missing retained void record or PDF.');
        $require(ActivityLog::where('action', 'finance.portal_invoice_voided_from_immigration')->where('entity_id', $ledger->id)
            ->where('properties->invoice_document_id', $voided->id)->count() === 1, 'Missing linked void audit entry.');
        $require($case->documents()->where('source_variant', 'engagement:written_agreement')->count() === 2, 'A written agreement was changed.');
        echo "Verified retained production PDF and one linked Finance void audit entry.\n";
        exit;
    }
    if ($mode === 'setup') {
        $password = Str::random(64);
        $staff = User::withoutEvents(fn () => User::create([
            'name' => 'Invoice Revision QA', 'email' => $staffEmail,
            'password' => $password, 'role' => User::ROLE_ADMIN, 'is_active' => true,
        ]));
        $adviser = User::withoutEvents(fn () => User::create([
            'name' => 'Invoice Revision Adviser', 'email' => $adviserEmail, 'password' => Str::random(64),
            'role' => User::ROLE_IMMIGRATION_ADVISER, 'is_active' => true,
            'iaa_licence_number' => 'QA'.$code, 'iaa_licence_expiry' => now()->addYear(),
        ]));
        $visa = VisaType::create([
            'code' => $code, 'name' => "Invoice Revision QA Visa {$code}", 'active' => false,
            'professional_fees' => 1800, 'inz_application_fee' => 1630,
        ]);
        $case = Lead::withoutEvents(fn () => Lead::create([
            'lead_id' => Lead::generateLeadId(), 'first_name' => 'Invoice Revision', 'last_name' => 'QA Example',
            'email' => $clientEmail, 'is_immigration_case' => true, 'inz_visa_type' => $visa->name,
        ]));
        $case->forceFill(['principal_fee_override' => 1800, 'principal_disbursement_override' => 1630])->saveQuietly();
        Auth::setUser($staff);
        Mail::fake();
        $flow = app(EngagementPackWorkflow::class);
        $prepared = $flow->prepare($case, [
            'engagement_type' => 'immigration_advice', 'signer_id' => $adviser->id, 'include_gst' => true,
            'types' => ['written_agreement', 'invoice'],
        ]);
        $saved = $flow->save($case, $prepared['token']);
        $review = $flow->review($case, $saved['pack_id']);
        $flow->send($case, $review['token']);
        $agreement = $case->documents()->where('source_variant', 'engagement:written_agreement')->sole();
        $agreement->update(['client_signed_at' => now(), 'client_signer_name' => 'Invoice QA Client']);
        $invoice = $case->documents()->where('source_variant', 'invoice')->sole();
        // The fixture is seeded as the deployment user and edited via PHP-FPM.
        // Give the shared staging group access to this disposable case directory.
        $disk = Storage::disk('local');
        $directory = dirname($disk->path($invoice->file_path));
        $require(chmod($directory, 02770), 'Cannot grant production web group access to the fixture directory.');
        foreach ($case->documents as $document) {
            $require(chmod($disk->path($document->file_path), 0660), 'Cannot grant production web group access to the fixture PDF.');
        }
        $require($invoice->receivable()->exists(), 'Original invoice did not post.');
        DB::beginTransaction();
        try {
            $invoice->receivable()->update(['status' => 'paid']);
            $blocked = false;
            try {
                $flow->invoiceRevision($case, $invoice->id);
            } catch (\Illuminate\Validation\ValidationException) {
                $blocked = true;
            }
            $require($blocked, 'An invoice marked paid must go through Finance.');
        } finally {
            DB::rollBack();
        }
        $removeCase = Lead::withoutEvents(fn () => Lead::create([
            'lead_id' => Lead::generateLeadId(), 'first_name' => 'Invoice Removal', 'last_name' => 'QA Example',
            'email' => $removeEmail, 'is_immigration_case' => true, 'inz_visa_type' => $visa->name,
        ]));
        $numbers = [];
        foreach ([false, true] as $paid) {
            $pack = $flow->prepare($removeCase, [
                'engagement_type' => 'immigration_advice', 'signer_id' => $adviser->id, 'include_gst' => true,
                'types' => ['written_agreement', 'invoice'],
            ]);
            $flow->save($removeCase, $pack['token']);
            $review = $flow->review($removeCase, $pack['pack_id']);
            $flow->send($removeCase, $review['token']);
            $issued = $removeCase->documents()->where('notes->engagement_pack_id', $pack['pack_id'])->where('source_variant', 'invoice')->sole();
            $row = $issued->receivable()->sole();
            if ($paid) {
                $row->payments()->create(['amount' => 50, 'paid_on' => now(), 'reference' => $code, 'recorded_by' => $staff->id]);
            }
            $numbers[$paid ? 'paidInvoice' : 'unpaidInvoice'] = $issued->invoice_number;
        }
        echo json_encode(compact('origin', 'staffEmail', 'password', 'clientEmail') + [
            'caseId' => $case->id, 'caseReference' => $case->lead_id, 'invoiceNumber' => $invoice->invoice_number,
        ] + $numbers, JSON_THROW_ON_ERROR);
        exit;
    }

    $token = getenv('QA_TOKEN');
    $require($mode === 'send' && Str::isUuid($token), 'Invalid verification input.');
    $staff = User::where('email', $staffEmail)->sole();
    $case = Lead::where('email', $clientEmail)->sole();
    Auth::setUser($staff);
    config(['mail.default' => 'array']);
    $transport = Mail::mailer('array')->getSymfonyTransport();
    $flow = app(EngagementPackWorkflow::class);
    $agreement = $case->documents()->where('source_variant', 'engagement:written_agreement')->sole();
    $agreementBefore = $agreement->getAttributes();
    $agreementPdf = Storage::disk('local')->get($agreement->file_path);
    $invoice = $case->documents()->where('source_variant', 'invoice')->oldest('id')->firstOrFail();
    $invoicePdf = Storage::disk('local')->get($invoice->file_path);
    $ledger = $invoice->receivable()->sole();
    $require((float) $ledger->amount === 3700.0, 'A draft changed the receivable.');
    $require(MessageLog::where('recipient_type', 'lead')->where('recipient_id', $case->id)->count() === 1, 'Preview or draft sent mail.');
    $require($flow->send($case, $token), 'Expected invoice-only send.');
    $replacement = $case->documents()->where('notes->invoice_revision_of', $invoice->id)->sole();
    $sent = $transport->messages()->sole()->getOriginalMessage();
    $attachments = $sent->getAttachments();
    $require(count($sent->getTo()) === 1 && $sent->getTo()[0]->getAddress() === $clientEmail
        && ! $sent->getCc() && ! $sent->getBcc() && count($attachments) === 1
        && $attachments[0]->getFilename() === $replacement->original_name
        && $attachments[0]->getBody() === Storage::disk('local')->get($replacement->file_path), 'Captured MIME attachment differs from the saved invoice.');
    $require($agreementBefore === $agreement->fresh()->getAttributes()
        && $agreementPdf === Storage::disk('local')->get($agreement->file_path), 'Written agreement was changed.');
    $require($invoicePdf === Storage::disk('local')->get($invoice->file_path)
        && $invoice->fresh()->notes['invoice_replaced_by'] === $replacement->id, 'Original invoice was not retained.');
    $require(FinanceReceivable::where('lead_id', $case->id)->count() === 1 && (float) $ledger->fresh()->amount === 3930.0,
        'Revised invoice did not update the same receivable.');
    echo "Verified one revised PDF in the rendered test email, unchanged signed agreement, original PDF history, and one updated receivable.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error::class.' at line '.$error->getLine().': '.$error->getMessage().PHP_EOL);
    exit(1);
}
