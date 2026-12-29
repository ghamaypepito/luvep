<?php

use App\Models\{ActivityLog, EngagementPackArchive, FinanceReceivable, Lead, MessageLog, User, VisaType};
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

$code = "MENULIVE-{$run}";
$staffEmail = "qa-engagement-menu-live-staff-{$run}@example.test";
$adviserEmail = "qa-engagement-menu-live-adviser-{$run}@example.test";
$clientEmail = "qa-engagement-menu-live-client-{$run}@example.test";
$require = function ($condition, string $message) {
    if (! $condition) {
        throw new RuntimeException($message);
    }
};

try {
    if ($mode === 'cleanup') {
        foreach (Lead::withTrashed()->where('email', $clientEmail)->get() as $case) {
            EngagementPackArchive::where('lead_id', $case->id)->delete();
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
        echo "Removed the disposable test records and login.
";
        exit;
    }
    $require(hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'resources/js/pages/portal/immigration/Engagement.jsx')), 'Wrong production menu revision.');
    if ($mode === 'verify-archive') {
        $case = Lead::where('email', $clientEmail)->sole();
        $archive = EngagementPackArchive::where('lead_id', $case->id)->sole();
        $documents = $case->documents()->where('notes->engagement_pack_id', $archive->pack_id)->get();
        $require($documents->count() === 2 && $documents->every(fn ($document) => Storage::disk('local')->exists($document->file_path)), 'The archived fixture must retain both source PDFs.');
        $invoice = $documents->firstWhere('source_variant', 'invoice');
        $require((float) $invoice->receivable()->sole()->amount === 3700.0, 'Archiving changed the fixture invoice balance.');
        echo "Archive retained the test agreement, invoice and Finance receivable.\n";
        exit;
    }
    $require($mode === 'setup', 'Invalid verification mode.');
    if ($mode === 'setup') {
        $password = Str::random(64);
        $staff = User::withoutEvents(fn () => User::create([
            'name' => 'Engagement Menu QA', 'email' => $staffEmail,
            'password' => $password, 'role' => User::ROLE_ADMIN, 'is_active' => true,
        ]));
        $adviser = User::withoutEvents(fn () => User::create([
            'name' => 'Engagement Menu QA Adviser', 'email' => $adviserEmail, 'password' => Str::random(64),
            'role' => User::ROLE_IMMIGRATION_ADVISER, 'is_active' => true,
            'iaa_licence_number' => 'QA'.$code, 'iaa_licence_expiry' => now()->addYear(),
        ]));
        $visa = VisaType::create([
            'code' => $code, 'name' => "Engagement Menu QA Visa {$code}", 'active' => false,
            'professional_fees' => 1800, 'inz_application_fee' => 1630,
        ]);
        $case = Lead::withoutEvents(fn () => Lead::create([
            'lead_id' => Lead::generateLeadId(), 'first_name' => 'Engagement Menu', 'last_name' => 'QA Example',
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
        $notes = $invoice->notes;
        unset($notes['invoice_revision_of'], $notes['invoice_items']);
        $invoice->update(['notes' => $notes]);
        echo json_encode(compact('origin', 'staffEmail', 'password') + [
            'caseId' => $case->id, 'caseReference' => $case->lead_id,
        ], JSON_THROW_ON_ERROR);
    }
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error).': '.explode(PHP_EOL, $error->getMessage())[0].PHP_EOL);
    exit(1);
}
