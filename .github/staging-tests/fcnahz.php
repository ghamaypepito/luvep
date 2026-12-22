<?php

use App\Models\CaseFinancePayment;
use App\Models\ActivityLog;
use App\Models\FinanceReceivable;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\PaymentProofReview;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$run = getenv('QA_RUN');
if (DB::connection()->getDatabaseName() !== 'epathways_staging' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}
$email = "qa-fcnahz-staff-{$run}@example.test";
$caseEmail = "qa-fcnahz-case-{$run}@example.test";
$caseName = "QA FCNAHZ {$run}";
$directory = "qa-fcnahz/{$run}";
$action = getenv('QA_ACTION');

if ($action === 'cleanup') {
    DB::transaction(function () use ($email, $caseEmail) {
        if ($lead = Lead::where('email', $caseEmail)->first()) {
            $documentIds = $lead->documents()->pluck('id');
            ActivityLog::where('action', 'payment_proof.relinked')->where('entity_type', LeadDocument::class)->whereIn('entity_id', $documentIds)->delete();
            PaymentProofReview::whereIn('document_id', $documentIds)->delete();
            CaseFinancePayment::where('lead_id', $lead->id)->delete();
            foreach (FinanceReceivable::where('lead_id', $lead->id)->get() as $receivable) {
                $receivable->payments()->delete();
                $receivable->deleteQuietly();
            }
            $lead->documents()->delete();
            $lead->deleteQuietly();
        }
        if ($staff = User::where('email', $email)->first()) {
            DB::table('sessions')->where('user_id', $staff->id)->delete();
            $staff->forceFill(['is_active' => false, 'password' => Str::random(64), 'remember_token' => null])->saveQuietly();
            $staff->deleteQuietly();
        }
    });
    Storage::disk('local')->deleteDirectory($directory);
    echo '{}';
    exit;
}

if ($action === 'verify') {
    $lead = Lead::where('email', $caseEmail)->sole();
    $staff = User::where('email', $email)->sole();
    $receivable = FinanceReceivable::where('lead_id', $lead->id)->sole();
    $receipts = $receivable->payments()->get()->keyBy('reference');
    if ($receipts->count() !== 3 || CaseFinancePayment::where('lead_id', $lead->id)->exists()
        || (float) $receipts['QA ORIGINAL TRANSFER']->amount !== 400.0 || (float) $receivable->balance !== 300.0) {
        throw new RuntimeException('Payment records changed.');
    }
    foreach (['inz-proof' => ['QA INZ TRANSFER', 300.0], 'consultancy-proof' => ['QA CONSULTANCY TRANSFER', 200.0]] as $file => [$reference, $amount]) {
        $proof = $lead->documents()->where('original_name', $file.'.png')->sole();
        $event = ActivityLog::where('action', 'payment_proof.relinked')->where('entity_type', LeadDocument::class)->where('entity_id', $proof->id)->sole();
        if ($proof->status !== 'Approved' || $proof->reviewed_by !== $staff->id || ! $proof->reviewed_at?->isSameDay(now()->subDay())
            || ! Storage::disk('local')->exists($proof->file_path) || (float) $receipts[$reference]->amount !== $amount
            || $proof->proofReview->ledger_payment_id !== $receipts[$reference]->id
            || $event->user_id !== $staff->id || $event->changes['before']['id'] !== 'ledger:'.$receipts['QA ORIGINAL TRANSFER']->id
            || $event->changes['after']['id'] !== 'ledger:'.$receipts[$reference]->id
            || $event->properties['reason'] !== 'Matched the file to its recorded transfer.') {
            throw new RuntimeException('Proof, original approval, or audit history failed verification.');
        }
    }
    echo '{}';
    exit;
}

if ($action !== 'setup') {
    exit(1);
}
$password = Str::random(40);
$paidAt = now()->subDays(2)->toDateString();
$secondDate = now()->subDay()->toDateString();
DB::transaction(function () use ($email, $password, $caseName, $caseEmail, $directory, $paidAt) {
    $staff = User::withoutEvents(fn () => User::create([
        'name' => 'QA Relink Admin', 'role' => 'admin', 'email' => $email, 'password' => $password, 'is_active' => true,
    ]));
    $lead = Lead::withoutEvents(fn () => Lead::create([
        'first_name' => $caseName, 'last_name' => 'Case', 'email' => $caseEmail, 'is_immigration_case' => true,
    ]));
    $invoice = LeadDocument::withoutEvents(fn () => LeadDocument::create([
        'lead_id' => $lead->id, 'original_name' => 'QA invoice.pdf', 'file_path' => "{$directory}/invoice.pdf",
        'mime' => 'application/pdf', 'source' => 'generated', 'source_variant' => 'invoice', 'status' => 'Approved',
        'invoice_number' => "INV-{$lead->id}", 'invoice_total' => 1200,
    ]));
    $number = "INVOICE-{$lead->id}";
    $receivable = FinanceReceivable::create([
        'lead_id' => $lead->id, 'invoice_no' => $number, 'client_name' => "{$caseName} Case", 'currency' => 'NZD',
        'amount' => 1200, 'issue_date' => now()->subWeek()->toDateString(), 'due_date' => now()->addWeek()->toDateString(),
        'status' => 'sent', 'notes' => "[afirmo-source:INVOICE:{$number}] Existing Luvep invoice document: {$invoice->id}",
    ]);
    $original = $receivable->payments()->create(['amount' => 400, 'paid_on' => $paidAt, 'reference' => 'QA ORIGINAL TRANSFER']);
    $receivable->payments()->create(['amount' => 300, 'paid_on' => now()->subDay()->toDateString(), 'reference' => 'QA INZ TRANSFER']);
    $receivable->payments()->create(['amount' => 200, 'paid_on' => now()->subDay()->toDateString(), 'reference' => 'QA CONSULTANCY TRANSFER']);
    foreach (['inz-proof', 'consultancy-proof'] as $name) {
        $path = "{$directory}/{$name}.png";
        $asset = imagecreatetruecolor(420, 250);
        imagefill($asset, 0, 0, imagecolorallocate($asset, 240, 248, 255));
        imagestring($asset, 5, 28, 28, 'STAGING TEST PAYMENT PROOF', imagecolorallocate($asset, 30, 48, 76));
        imagestring($asset, 4, 28, 58, strtoupper($name), imagecolorallocate($asset, 30, 48, 76));
        ob_start();
        imagepng($asset);
        $png = ob_get_clean();
        $disk = Storage::disk('local');
        if (! $disk->put($path, $png)) {
            throw new RuntimeException('Unable to create staging proof fixture.');
        }
        // The SSH runner seeds the file. PHP-FPM serves and deletes it.
        $file = $disk->path($path);
        if (! chmod(dirname(dirname($file)), 02775) || ! chmod(dirname($file), 02775) || ! chmod($file, 0664)) {
            throw new RuntimeException('Unable to set permissions on the staging fixture.');
        }
        $proof = LeadDocument::withoutEvents(fn () => LeadDocument::create([
            'lead_id' => $lead->id, 'original_name' => $name.'.png', 'file_path' => $path, 'mime' => 'image/png',
            'size' => strlen($png), 'source' => 'upload', 'source_variant' => 'proof_of_payment', 'status' => 'Approved',
            'reviewed_by' => $staff->id, 'reviewed_at' => now()->subDay(),
        ]));
        PaymentProofReview::create([
            'document_id' => $proof->id, 'invoice_document_id' => $invoice->id,
            'ledger_payment_id' => $original->id, 'supporting' => true,
        ]);
    }
});
echo json_encode(compact('email', 'password', 'caseName', 'secondDate'), JSON_THROW_ON_ERROR);
