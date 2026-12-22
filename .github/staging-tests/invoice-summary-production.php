<?php

use App\Models\CaseFinancePayment;
use App\Models\FinanceReceivable;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\PaymentProofReview;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-production') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$run = getenv('QA_RUN');
if (DB::connection()->getDatabaseName() !== 'epathways_production' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}
$email = "qa-live-pr366-staff-{$run}@example.test";
$caseEmail = "qa-live-pr366-case-{$run}@example.test";
$caseName = "QA LIVE PR366 {$run}";
$directory = "qa-live-pr366/{$run}";
$action = getenv('QA_ACTION');

if ($action === 'cleanup') {
    DB::transaction(function () use ($email, $caseEmail) {
        if ($lead = Lead::where('email', $caseEmail)->first()) {
            $documentIds = $lead->documents()->pluck('id');
            PaymentProofReview::whereIn('document_id', $documentIds)->delete();
            CaseFinancePayment::where('lead_id', $lead->id)->delete();
            foreach (FinanceReceivable::where('lead_id', $lead->id)->get() as $receivable) {
                $receivable->payments()->delete();
                $receivable->deleteQuietly();
            }
            DB::table('case_views')->where('lead_id', $lead->id)->delete();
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
    $receivable = FinanceReceivable::where('lead_id', $lead->id)->sole();
    $transfer = CaseFinancePayment::where('lead_id', $lead->id)->sole();
    $proof = $lead->documents()->where('original_name', 'prior-receipt.png')->sole();
    $newProof = $lead->documents()->where('original_name', 'second-transfer.png')->sole();
    $prior = $receivable->payments()->sole();
    if ((float) $prior->amount !== 400.0 || (float) $transfer->amount !== 300.0 ||
        (int) $proof->proofReview?->ledger_payment_id !== $prior->id ||
        (int) $newProof->proofReview?->finance_payment_id !== $transfer->id ||
        $lead->documents()->where('original_name', 'unconfirmed-copy.png')->exists() ||
        Storage::disk('local')->exists("{$directory}/unconfirmed-copy.png")) {
        exit(1);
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
DB::transaction(function () use ($email, $password, $caseName, $caseEmail, $directory, $paidAt, $run) {
    User::withoutEvents(fn () => User::create([
        'name' => 'QA Invoice Admin', 'role' => 'admin', 'email' => $email, 'password' => $password, 'is_active' => true,
    ]));
    $lead = Lead::withoutEvents(fn () => Lead::create([
        'first_name' => $caseName, 'last_name' => 'Case', 'email' => $caseEmail, 'is_immigration_case' => true,
    ]));
    $invoice = LeadDocument::withoutEvents(fn () => LeadDocument::create([
        'lead_id' => $lead->id, 'original_name' => 'QA invoice.pdf', 'file_path' => "{$directory}/invoice.pdf",
        'mime' => 'application/pdf', 'source' => 'generated', 'source_variant' => 'invoice', 'status' => 'Approved',
        'invoice_number' => "QA-PR366-{$run}", 'invoice_total' => 1200,
    ]));
    $number = $invoice->invoice_number;
    $receivable = FinanceReceivable::create([
        'lead_id' => $lead->id, 'invoice_no' => $number, 'client_name' => "{$caseName} Case", 'currency' => 'NZD',
        'amount' => 1200, 'issue_date' => now()->subWeek()->toDateString(), 'due_date' => now()->addWeek()->toDateString(),
        'status' => 'sent', 'notes' => "[afirmo-source:INVOICE:{$number}] Existing Luvep invoice document: {$invoice->id}",
    ]);
    $receivable->payments()->create(['amount' => 400, 'paid_on' => $paidAt, 'reference' => 'QA PRIOR TRANSFER']);
    foreach (['prior-receipt', 'second-transfer', 'unconfirmed-copy'] as $name) {
        $path = "{$directory}/{$name}.png";
        $asset = imagecreatetruecolor(420, 250);
        imagefill($asset, 0, 0, imagecolorallocate($asset, 240, 248, 255));
        imagestring($asset, 5, 28, 28, 'PRODUCTION QA PAYMENT PROOF', imagecolorallocate($asset, 30, 48, 76));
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
        LeadDocument::withoutEvents(fn () => LeadDocument::create([
            'lead_id' => $lead->id, 'original_name' => $name.'.png', 'file_path' => $path, 'mime' => 'image/png',
            'size' => strlen($png), 'source' => 'upload', 'source_variant' => 'proof_of_payment', 'status' => 'Submitted',
        ]));
    }
});
echo json_encode(compact('email', 'password', 'caseName', 'secondDate'), JSON_THROW_ON_ERROR);
