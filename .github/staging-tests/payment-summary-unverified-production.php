<?php

use App\Models\FinanceReceivable;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use Illuminate\Support\Facades\DB;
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
$email = "qa-live-pr367-staff-{$run}@example.test";
$casePrefix = "QA LIVE PR367 {$run}";
$cases = [
    'legacy' => 'Legacy with total',
    'missing-total' => 'Legacy without total',
    'paid' => 'Confirmed paid',
    'partial' => 'Confirmed partial',
    'mixed' => 'Confirmed and legacy',
];

if (getenv('QA_ACTION') === 'cleanup') {
    DB::transaction(function () use ($cases, $run, $email) {
        foreach (array_keys($cases) as $key) {
            $lead = Lead::where('email', "qa-live-pr367-{$key}-{$run}@example.test")->first();
            if (! $lead) {
                continue;
            }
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
    echo '{}';
    exit;
}

if (getenv('QA_ACTION') !== 'setup') {
    exit(1);
}
$password = Str::random(40);
$paymentDate = now()->subDay()->toDateString();
DB::transaction(function () use ($email, $password, $casePrefix, $cases, $run, $paymentDate) {
    User::withoutEvents(fn () => User::create([
        'name' => 'QA Summary Admin', 'role' => 'admin', 'email' => $email, 'password' => $password, 'is_active' => true,
    ]));
    foreach ($cases as $key => $label) {
        $lead = Lead::withoutEvents(fn () => Lead::create([
            'first_name' => $casePrefix, 'last_name' => $label,
            'email' => "qa-live-pr367-{$key}-{$run}@example.test", 'is_immigration_case' => true,
        ]));
        $invoice = LeadDocument::withoutEvents(fn () => LeadDocument::create([
            'lead_id' => $lead->id, 'original_name' => 'QA invoice.pdf', 'file_path' => "qa-live-pr367/{$run}/{$key}.pdf",
            'mime' => 'application/pdf', 'source' => 'generated', 'source_variant' => 'invoice', 'status' => 'Approved',
            'invoice_number' => "QA-LIVE-PR367-{$run}-{$key}", 'invoice_total' => $key === 'missing-total' ? null : 1200,
            'notes' => ['engagement_currency' => 'NZD'],
        ]));
        if (in_array($key, ['paid', 'partial', 'mixed'], true)) {
            $receivable = FinanceReceivable::create([
                'lead_id' => $lead->id, 'invoice_document_id' => $invoice->id, 'invoice_no' => $invoice->invoice_number,
                'client_name' => "{$casePrefix} {$label}", 'currency' => 'NZD', 'amount' => 1200,
                'issue_date' => now()->subWeek()->toDateString(), 'due_date' => now()->addWeek()->toDateString(), 'status' => 'sent',
            ]);
            $receivable->payments()->create(['amount' => $key === 'partial' ? 400 : 1200, 'paid_on' => $paymentDate, 'reference' => 'QA LIVE PR367 TRANSFER']);
        }
        if ($key === 'mixed') {
            $invoice->replicate()->forceFill([
                'invoice_number' => "QA-LIVE-PR367-{$run}-mixed-older", 'invoice_total' => 300,
            ])->saveQuietly();
        }
    }
});
echo json_encode(compact('email', 'password', 'casePrefix', 'paymentDate'), JSON_THROW_ON_ERROR);
