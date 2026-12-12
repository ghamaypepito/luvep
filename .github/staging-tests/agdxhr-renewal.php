<?php

use App\Http\Controllers\Portal\Accommodation\MoveOutController;
use App\Models\AccommodationMoveOut;
use App\Models\PreTenancyForm;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Accommodation\MoveOutWorkflow;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('RENEWAL_QA_RUN');
$mode = getenv('RENEWAL_QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}

$staffEmail = "qa-agdxhr-staff-{$run}@example.test";
$tenantEmail = "qa-agdxhr-tenant-{$run}@example.test";
$propertyCode = 'QAR-'.$run;
$propertyName = 'Staging Test Property';
$tenantName = 'Renewal QA '.$run;
$previousName = 'Previous agreement (staging fixture).pdf';
$renewalName = 'Signed renewal agreement (staging fixture).pdf';
$propertyQuery = fn () => Property::where('code', $propertyCode)->where('name', $propertyName);
$staffQuery = fn () => User::where('email', $staffEmail)->where('role', 'accommodation');
$tenantQuery = fn (Property $property) => Tenant::withTrashed()->where('property_id', $property->id)->where('email', $tenantEmail);
$check = function (bool $condition, string $step): void {
    if (! $condition) {
        throw new RuntimeException($step);
    }
};

try {
    if ($mode === 'cleanup') {
        if ($staff = $staffQuery()->first()) {
            $staff->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
            DB::table('sessions')->where('user_id', $staff->id)->delete();
        }
        if ($property = $propertyQuery()->first()) {
            if ($tenant = $tenantQuery($property)->first()) {
                $privatePaths = $tenant->documents()->pluck('path')->all();
                $privatePaths = array_unique([...$privatePaths, "tenants/{$tenant->id}/agdxhr-previous-fixture.pdf"]);
                $localPaths = [];
                DB::transaction(function () use ($tenant, $property, &$localPaths, &$privatePaths, $check) {
                    foreach ($privatePaths as $path) {
                        $check(str_starts_with($path, "tenants/{$tenant->id}/"), 'Unexpected fixture document path');
                    }
                    $records = AccommodationMoveOut::where('tenant_id', $tenant->id)->where('property_id', $property->id)->get();
                    foreach ($records as $record) {
                        foreach ($record->events()->where('action', 'send_renewal_agreement')->get() as $event) {
                            foreach ($event->details['files'] ?? [] as $file) {
                                $check(str_starts_with($file['path'], "move-out/{$record->id}/"), 'Unexpected renewal attachment path');
                                $privatePaths[] = $file['path'];
                            }
                        }
                        $record->renewal_form_id = null;
                        $record->saveQuietly();
                        foreach (PreTenancyForm::where('renewal_move_out_id', $record->id)->get() as $form) {
                            foreach ($form->data['documents'] ?? [] as $document) {
                                $check(str_starts_with($document['path'], "pre-tenancy-general/{$form->id}/"), 'Unexpected fixture form path');
                                $localPaths[] = $document['path'];
                            }
                            $form->delete();
                        }
                        $record->delete();
                    }
                    Tenant::withoutEvents(fn () => $tenant->forceDelete());
                    Property::withoutEvents(fn () => $property->delete());
                });
                $check(Storage::disk('tenant_private')->delete($privatePaths), 'Fixture PDF cleanup');
                $check(Storage::disk('local')->delete($localPaths), 'Fixture form upload cleanup');
            } else {
                Property::withoutEvents(fn () => $property->delete());
            }
        }
        echo "Synthetic records and files removed, and QA access disabled.\n";
        exit;
    }

    $check(DB::table('migrations')->where('migration', '2026_12_07_120000_link_accommodation_renewal_forms')->exists(), 'Renewal migration missing');
    $deployedHash = hash('sha256', implode('', [
        hash_file('sha256', 'app/Services/Accommodation/MoveOutWorkflow.php'),
        hash_file('sha256', 'app/Http/Controllers/Portal/Accommodation/MoveOutController.php'),
        hash_file('sha256', 'resources/js/pages/portal/accommodation/MoveOutShow.jsx'),
        hash_file('sha256', 'app/Services/Accommodation/RenewalMessages.php'),
    ]));
    $check(hash_equals(getenv('RENEWAL_QA_HASH') ?: '', $deployedHash), 'Unexpected deployed version');

    if ($mode === 'setup') {
        $check(! $propertyQuery()->exists() && ! User::withTrashed()->where('email', $staffEmail)->exists(), 'Fixture already exists');
        $password = Str::random(52);
        $today = now('Pacific/Auckland')->startOfDay();
        // The automatic job runs only on the scheduled day. Keep the check-in date in the past.
        $end = $today->copy()->addDays(15);
        $newStart = $end->copy()->addDay();
        $newEnd = $newStart->copy()->addYear()->subDay();
        [$staff, $tenant] = DB::transaction(function () use ($staffEmail, $password, $tenantEmail, $propertyCode, $propertyName, $today, $end, $run) {
            $staff = User::withoutEvents(fn () => User::create([
                'name' => 'Accommodation QA', 'email' => $staffEmail, 'password' => $password,
                'role' => 'accommodation', 'is_active' => true,
            ]));
            $property = Property::withoutEvents(fn () => Property::create([
                'name' => $propertyName, 'address' => $propertyName, 'code' => $propertyCode,
                'is_active' => true, 'total_rooms' => 1, 'rent_single' => 200, 'status' => 'unavailable',
            ]));
            $tenant = Tenant::withoutEvents(fn () => Tenant::create([
                'first_name' => 'Renewal QA', 'family_name' => $run, 'property_id' => $property->id, 'email' => $tenantEmail,
                'contract_type' => 'fixed_term', 'contract_start' => $today->copy()->subMonthsNoOverflow(9)->toDateString(),
                'contract_end' => $end->toDateString(), 'current_status' => 'active', 'weekly_rent_nzd' => 200,
                'bond_paid_nzd' => 350.50,
            ]));

            return [$staff, $tenant];
        });
        $previousPdf = Barryvdh\DomPDF\Facade\Pdf::loadHTML('<p>Previous agreement test fixture. No executed agreement.</p>')->output();
        $renewalPdf = Barryvdh\DomPDF\Facade\Pdf::loadHTML('<p>Renewal agreement test fixture. No executed agreement.</p>')->output();
        $path = "tenants/{$tenant->id}/agdxhr-previous-fixture.pdf";
        $check(Storage::disk('tenant_private')->put($path, $previousPdf), 'Store previous fixture PDF');
        $fixturePath = Storage::disk('tenant_private')->path($path);
        // The SSH fixture and web worker share the staging storage group.
        $check(chmod(dirname($fixturePath), 02770) && chmod($fixturePath, 0660), 'Set permissions on synthetic agreement only');
        $tenant->documents()->create(['category' => 'tenancy_agreement', 'path' => $path, 'name' => $previousName,
            'size' => strlen($previousPdf), 'uploaded_by' => $staff->id]);
        echo json_encode([
            'origin' => $origin, 'email' => $staffEmail, 'password' => $password, 'tenantEmail' => $tenantEmail,
            'tenantId' => $tenant->id, 'tenantName' => $tenantName, 'propertyName' => $propertyName,
            'newStart' => $newStart->toDateString(), 'newEnd' => $newEnd->toDateString(), 'previousName' => $previousName,
            'renewalName' => $renewalName, 'previousPdf' => base64_encode($previousPdf), 'pdf' => base64_encode($renewalPdf),
        ], JSON_THROW_ON_ERROR);
        exit;
    }

    $property = $propertyQuery()->sole();
    $tenant = $tenantQuery($property)->sole();
    $record = AccommodationMoveOut::where('tenant_id', $tenant->id)->where('property_id', $property->id)->sole();
    if (in_array($mode, ['invite', 'agreement'], true)) {
        $staff = $staffQuery()->sole();
        $check($tenant->email === $tenantEmail && $tenant->current_status === 'active', 'Synthetic recipient or tenancy mismatch');
        $record->forceFill(['automatic_email' => false])->saveQuietly();

        config(['mail.default' => 'array']);
        $check(Mail::mailer()->getSymfonyTransport() instanceof \Illuminate\Mail\Transport\ArrayTransport,
            'Synthetic fixture must use captured mail');
        $messages = [];
        Event::listen(MessageSent::class, function (MessageSent $event) use (&$messages) {
            $messages[] = $event->message;
        });
        $controller = app(MoveOutController::class);
        $app['session']->driver('array')->start();
        $app->instance('session.store', $app['session']->driver('array'));
        $advance = function (string $action, array $input = [], array $files = []) use ($staff, $record, $app, $controller) {
            $request = Request::create("/portal/accommodation/move-out/{$record->id}/advance", 'POST', ['action' => $action] + $input, [], $files);
            $request->setUserResolver(fn () => $staff);
            $request->setLaravelSession($app['session.store']);
            $controller->advance($request, $record->fresh(), app(MoveOutWorkflow::class));
        };

        $checkEmail = function (int $index, string $subject) use (&$messages, $tenantEmail, $check) {
            $message = $messages[$index] ?? null;
            $check($message && $message->getTo()[0]->getAddress() === $tenantEmail && $message->getSubject() === $subject,
                'Captured recipient or subject did not match '.$subject);
            return $message;
        };

        if ($mode === 'invite') {
            $check(! $record->decision && $record->check_in_on->toDateString() < now('Pacific/Auckland')->toDateString(), 'Unexpected fixture decision or schedule');
            DB::beginTransaction();
            try {
                $moveOutDate = $record->agreement_ends_on->toDateString();
                $updatedDate = $record->agreement_ends_on->addDay()->toDateString();
                $advance('confirm_move', ['move_out_on' => $moveOutDate, 'notes' => 'Synthetic handover regression.']);
                $checkEmail(0, 'Your Exalt move-out and key handover');
                $advance('confirm_move', ['move_out_on' => $updatedDate, 'notes' => 'Synthetic date revision.']);
                $handover = $checkEmail(1, 'Your Exalt move-out and key handover');
                $check(str_contains($handover->getTextBody(), $updatedDate)
                    && $record->fresh()->move_out_on?->toDateString() === $updatedDate, 'Revised handover date missing');
            } finally {
                DB::rollBack();
            }

            $advance('check_in');
            $checkIn = $checkEmail(2, 'Check in about your tenancy');
            $check(str_contains($checkIn->getTextBody(), 'coming to an end on '.$record->agreement_ends_on->format('j F Y'))
                && str_contains($checkIn->getTextBody(), 'whether you’d like to renew or if you’re planning to move out'), 'Check-in date or wording missing');
            $advance('renew', ['notes' => 'Synthetic tenant requested renewal.']);
            $invitation = $checkEmail(3, 'Thank you for choosing to renew');
            $check(str_contains($invitation->getTextBody(), 'please complete the pre-tenancy form'), 'Form email wording missing');
            $check(preg_match('~https://staging\.epathways\.co\.nz/apply/tenancy-renewal/[A-Za-z0-9]{64}~', $invitation->getTextBody(), $match) === 1,
                'Private renewal form link missing');
            $check(! str_contains($record->events()->where('action', 'renew')->sole()->details['email']['body'], $match[0]), 'Private link was stored in history');
            echo json_encode(['formUrl' => $match[0]], JSON_THROW_ON_ERROR);
            exit;
        }

        $check($record->decision === 'renewal' && $record->renewal_form_id && ! $record->closed_at, 'Agreement fixture needs the submitted renewal form');
        $pdf = Barryvdh\DomPDF\Facade\Pdf::loadHTML('<p>Unsigned renewal QA PDF. No executed agreement.</p>')->output();
        $file = tempnam(sys_get_temp_dir(), 'agdxhr-');
        try {
            file_put_contents($file, $pdf);
            $uploads = ['files' => [new UploadedFile($file, 'Staging renewal for signing.pdf', 'application/pdf', null, true)]];
            $advance('send_renewal_agreement', [], $uploads);
            $message = $checkEmail(0, 'Your new agreement is ready to sign');
            $parts = $message->getAttachments();
            $check(str_contains($message->getTextBody(), 'Thank you for completing the pre-tenancy form.')
                && count($parts) === 1 && $parts[0]->getFilename() === 'Staging renewal for signing.pdf'
                && hash('sha256', $parts[0]->getBody()) === hash('sha256', $pdf), 'Agreement wording or attached PDF mismatch');
            try {
                $advance('send_renewal_agreement', [], $uploads);
                throw new RuntimeException('Duplicate agreement email was accepted');
            } catch (\Illuminate\Validation\ValidationException $error) {
                $check(isset($error->errors()['action']) && count($messages) === 1, 'Duplicate send did not stop before mail');
            }
        } finally {
            unlink($file);
        }

        echo json_encode(['passed' => true], JSON_THROW_ON_ERROR);
        exit;
    }

    $check($mode === 'verify' && $record->decision === 'renewal' && $record->closed_at !== null, 'Renewal completion missing');
    $form = PreTenancyForm::where('renewal_move_out_id', $record->id)->sole();
    $check($record->renewal_form_id === $form->id && $form->property_address === $propertyName, 'Form linkage or property mismatch');
    $check($tenant->current_status === 'active' && (float) $tenant->bond_paid_nzd === 350.50, 'Active status or bond changed');
    $check(Tenant::where('property_id', $property->id)->count() === 1, 'Duplicate tenant created');
    $check(! AccommodationMoveOut::pendingRenewals()->whereKey($record->id)->exists(), 'Completed renewal still counted');
    $sent = $record->events()->where('action', 'send_renewal_agreement')->sole();
    $check((int) $sent->details['renewal_form_id'] === $form->id && Storage::disk('tenant_private')->exists($sent->details['files'][0]['path']), 'Agreement email history or attached PDF missing');
    $check(! $record->events()->where('action', 'confirm_move')->exists(), 'Handover test did not roll back');
    $completed = $record->events()->where('action', 'complete_renewal')->sole();
    $documents = $tenant->documents()->where('category', 'tenancy_agreement')->get();
    $check($documents->count() === 2 && $documents->firstWhere('name', $renewalName)?->id === $completed->details['tenant_document_id']
        && $documents->contains('name', $previousName), 'Tenant agreement documents or Move-Out reference missing');
    foreach ($documents as $document) {
        $check(Storage::disk('tenant_private')->exists($document->path), 'Agreement PDF missing from private storage');
    }
    echo "PASS: captured check-in, form, agreement and handover emails, one linked renewal form, original tenant and bond, and completed PDF filing.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Renewal staging fixture failed in {$mode} (".$error::class.").\n");
    if ($error instanceof RuntimeException && $error::class === RuntimeException::class) {
        fwrite(STDERR, $error->getMessage()."\n");
    }
    exit(1);
}
