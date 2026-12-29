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

$code = "INVOICE-MENU-{$run}";
$staffEmail = "qa-invoice-menu-staff-{$run}@example.test";
$adviserEmail = "qa-invoice-menu-adviser-{$run}@example.test";
$clientEmail = "qa-invoice-menu-client-{$run}@example.test";
$removeEmail = "qa-invoice-menu-remove-{$run}@example.test";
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
    $require(hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'resources/js/pages/portal/immigration/Invoice.jsx')), 'Wrong staging revision.');
    if ($mode === 'setup') {
        $password = Str::random(64);
        $staff = User::withoutEvents(fn () => User::create([
            'name' => 'Invoice Menu QA', 'email' => $staffEmail,
            'password' => $password, 'role' => User::ROLE_ADMIN, 'is_active' => true,
        ]));
        $adviser = User::withoutEvents(fn () => User::create([
            'name' => 'Invoice Menu QA Adviser', 'email' => $adviserEmail, 'password' => Str::random(64),
            'role' => User::ROLE_IMMIGRATION_ADVISER, 'is_active' => true,
            'iaa_licence_number' => 'QA'.$code, 'iaa_licence_expiry' => now()->addYear(),
        ]));
        $visa = VisaType::create([
            'code' => $code, 'name' => "Invoice Menu QA Visa {$code}", 'active' => false,
            'professional_fees' => 1800, 'inz_application_fee' => 1630,
        ]);
        Auth::setUser($staff);
        Mail::fake();
        $flow = app(EngagementPackWorkflow::class);
        $removeCase = Lead::withoutEvents(fn () => Lead::create([
            'lead_id' => Lead::generateLeadId(), 'first_name' => 'Invoice Menu', 'last_name' => 'QA Example',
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
        $disk = Storage::disk('local');
        foreach ($removeCase->documents as $document) {
            $require(chmod(dirname($disk->path($document->file_path)), 02770), 'Cannot grant the staging web group access to test documents.');
            $require(chmod($disk->path($document->file_path), 0660), 'Cannot grant the staging web group access to the test PDF.');
        }
        echo json_encode(compact('origin', 'staffEmail', 'password') + [
            'caseId' => $removeCase->id,
        ] + $numbers, JSON_THROW_ON_ERROR);
        exit;
    }

    throw new RuntimeException('Unknown test mode.');
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error).': '.explode(PHP_EOL, $error->getMessage())[0].PHP_EOL);
    exit(1);
}
