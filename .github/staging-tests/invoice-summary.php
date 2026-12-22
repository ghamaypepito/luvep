<?php

use App\Models\FinanceReceivable;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== getcwd().'/database/qa-invoice-summary.sqlite') {
    exit(1);
}
$password = Str::random(32);
$email = 'qa-finance@example.test';
User::withoutEvents(fn () => User::create([
    'name' => 'QA Admin', 'role' => 'admin', 'email' => $email, 'password' => $password, 'is_active' => true,
]));
$lead = Lead::create(['first_name' => 'QA Sample', 'last_name' => 'Case', 'email' => 'qa-case@example.test', 'is_immigration_case' => true]);
$invoice = LeadDocument::create([
    'lead_id' => $lead->id, 'original_name' => 'QA invoice.pdf', 'file_path' => 'synthetic/invoice.pdf', 'mime' => 'application/pdf',
    'source' => 'generated', 'source_variant' => 'invoice', 'status' => 'StaffShared',
    'invoice_number' => 'INV-90042', 'invoice_total' => 1200,
]);
$receivable = FinanceReceivable::create([
    'lead_id' => $lead->id, 'invoice_no' => 'INVOICE-90042',
    'client_name' => 'QA Sample Case', 'currency' => 'NZD', 'amount' => 1200,
    'issue_date' => '2026-11-01', 'due_date' => '2026-11-15', 'status' => 'sent',
    'notes' => "[afirmo-source:INVOICE:INVOICE-90042] Existing Luvep invoice document: {$invoice->id}",
]);
$receivable->payments()->create(['amount' => 400, 'paid_on' => '2026-11-02', 'reference' => 'QA PAYMENT 001']);
foreach (['supporting-file', 'unconfirmed-copy'] as $name) {
    $path = "synthetic/{$name}.png";
    $asset = imagecreatetruecolor(420, 250);
    imagefill($asset, 0, 0, imagecolorallocate($asset, 240, 248, 255));
    imagestring($asset, 5, 28, 28, 'SYNTHETIC PAYMENT PROOF', imagecolorallocate($asset, 30, 48, 76));
    ob_start();
    imagepng($asset);
    Storage::disk('local')->put($path, ob_get_clean());
    LeadDocument::create([
        'lead_id' => $lead->id, 'original_name' => $name.'.png', 'file_path' => $path,
        'mime' => 'image/png', 'size' => 900, 'source' => 'upload', 'source_variant' => 'proof_of_payment', 'status' => 'Submitted',
    ]);
}
echo json_encode(compact('email', 'password'), JSON_THROW_ON_ERROR);
