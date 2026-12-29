<?php

use App\Mail\ReviewedEngagementMail;
use App\Models\{FinanceReceivable, Lead, MessageLog, User, VisaType};
use App\Services\Immigration\EngagementPackWorkflow;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\{Auth, DB, Mail, Storage};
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

$code = "CAW4L1-{$run}";
$staffEmail = "qa-caw4l1-staff-{$run}@example.test";
$adviserEmail = "qa-caw4l1-adviser-{$run}@example.test";
$clientEmail = "qa-caw4l1-client-{$run}@example.test";
$removeEmail = "qa-caw4l1-remove-{$run}@example.test";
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
            $user->forceDeleteQuietly();
        });
        exit;
    }
    $require(hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Http/Controllers/Portal/ImmigrationController.php')), 'Wrong staging revision.');
    if ($mode === 'diagnose-page') {
        $logs = glob(storage_path('logs/laravel*.log'));
        usort($logs, fn ($first, $second) => filemtime($second) <=> filemtime($first));
        if ($logs) {
            $log = new SplFileObject($logs[0]);
            $log->seek(PHP_INT_MAX);
            $log->seek(max(0, $log->key() - 1250));
            $last = null;
            while (! $log->eof()) {
                $line = $log->fgets();
                if (preg_match('/Immigration invoice page failed (\{.*\})/', $line, $match)) {
                    $last = json_decode($match[1], true)['error'] ?? null;
                }
            }
            if ($last) {
                $reason = explode(' (Connection:', $last, 2)[0];
                echo 'Invoice page error: '.mb_substr($reason, 0, 240).PHP_EOL;
            }
        }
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
        $require(chmod($directory, 02770), 'Cannot grant staging web group access to the fixture directory.');
        foreach ($case->documents as $document) {
            $require(chmod($disk->path($document->file_path), 0660), 'Cannot grant staging web group access to the fixture PDF.');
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
        $notes = $invoice->notes;
        unset($notes['invoice_revision_of'], $notes['invoice_items']);
        $invoice->update(['notes' => $notes]);
        echo json_encode(compact('origin', 'staffEmail', 'password', 'clientEmail') + [
            'caseId' => $case->id, 'caseReference' => $case->lead_id, 'invoiceNumber' => $invoice->invoice_number,
        ] + $numbers, JSON_THROW_ON_ERROR);
        exit;
    }

    $token = getenv('QA_TOKEN');
    $require(in_array($mode, ['send', 'diagnose-save'], true) && Str::isUuid($token), 'Invalid verification input.');
    $staff = User::where('email', $staffEmail)->sole();
    $case = Lead::where('email', $clientEmail)->sole();
    Auth::setUser($staff);
    Mail::fake();
    $flow = app(EngagementPackWorkflow::class);
    if ($mode === 'diagnose-save') {
        $logs = glob(storage_path('logs/laravel*.log'));
        usort($logs, fn ($first, $second) => filemtime($second) <=> filemtime($first));
        if ($logs) {
            $log = new SplFileObject($logs[0]);
            $log->seek(PHP_INT_MAX);
            $end = $log->key();
            $log->seek(max(0, $end - 300));
            $recent = '';
            while (! $log->eof()) {
                $recent .= $log->fgets();
            }
            foreach (array_reverse(preg_split('/(?=^\[\d{4}-\d{2}-\d{2} )/m', $recent)) as $entry) {
                if (str_contains($entry, 'EngagementPackWorkflow')) {
                    if (preg_match('/"exception":"\[object\] \(([\w\\\]+)\(code: [^)]*\): .*? at ([^:\n]+:\d+)/', $entry, $match)) {
                        fwrite(STDERR, "HTTP save exception: {$match[1]} at ".basename($match[2]).PHP_EOL);
                    }
                    if (str_contains($entry, 'The document PDF could not be saved.')) {
                        fwrite(STDERR, "HTTP save could not write the fixture PDF.\n");
                    }
                    break;
                }
            }
        }
        $flow->save($case, $token);
        exit;
    }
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
    $sent = Mail::sent(ReviewedEngagementMail::class)->sole();
    $require($sent->hasTo($clientEmail) && count($sent->files) === 1 && $sent->files[0]['type'] === 'invoice'
        && base64_decode($sent->files[0]['bytes']) === Storage::disk('local')->get($replacement->file_path), 'Mail attachment differs from saved invoice.');
    $require($agreementBefore === $agreement->fresh()->getAttributes()
        && $agreementPdf === Storage::disk('local')->get($agreement->file_path), 'Written agreement was changed.');
    $require($invoicePdf === Storage::disk('local')->get($invoice->file_path)
        && $invoice->fresh()->notes['invoice_replaced_by'] === $replacement->id, 'Original invoice was not retained.');
    $require(FinanceReceivable::where('lead_id', $case->id)->count() === 1 && (float) $ledger->fresh()->amount === 3930.0,
        'Revised invoice did not update the same receivable.');
    echo "Verified one revised PDF in the captured email, unchanged signed agreement, original PDF history, and one updated receivable.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error::class.' at line '.$error->getLine().': '.$error->getMessage().PHP_EOL);
    exit(1);
}
