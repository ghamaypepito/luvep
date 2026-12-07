<?php

use App\Http\Controllers\Portal\Accommodation\MoveOutController;
use App\Models\AccommodationMoveOut;
use App\Models\PreTenancyForm;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Accommodation\MoveOutWorkflow;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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

$staffEmail = "qa-nldljb-staff-{$run}@example.test";
$tenantEmail = "qa-nldljb-tenant-{$run}@example.test";
$propertyCode = 'QAR-'.$run;
$propertyName = 'Staging Test Property';
$tenantName = 'Renewal Test Tenant';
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
                $privatePaths = array_unique([...$privatePaths, "tenants/{$tenant->id}/nldljb-previous-fixture.pdf"]);
                $localPaths = [];
                DB::transaction(function () use ($tenant, $property, &$localPaths, $privatePaths, $check) {
                    foreach ($privatePaths as $path) {
                        $check(str_starts_with($path, "tenants/{$tenant->id}/"), 'Unexpected fixture document path');
                    }
                    $records = AccommodationMoveOut::where('tenant_id', $tenant->id)->where('property_id', $property->id)->get();
                    foreach ($records as $record) {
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
    $check(hash_equals(getenv('RENEWAL_QA_HASH') ?: '', hash_file('sha256', 'app/Services/Accommodation/MoveOutWorkflow.php')), 'Unexpected deployed version');

    if ($mode === 'setup') {
        $check(! $propertyQuery()->exists() && ! User::withTrashed()->where('email', $staffEmail)->exists(), 'Fixture already exists');
        $password = Str::random(52);
        $today = now('Pacific/Auckland')->startOfDay();
        // Keep the initial check-in outside the scheduler window without changing staging settings.
        $end = $today->copy()->addMonthsNoOverflow(3);
        $newStart = $end->copy()->addDay();
        $newEnd = $newStart->copy()->addYear()->subDay();
        [$staff, $tenant] = DB::transaction(function () use ($staffEmail, $password, $tenantEmail, $propertyCode, $propertyName, $today, $end) {
            $staff = User::withoutEvents(fn () => User::create([
                'name' => 'Accommodation QA', 'email' => $staffEmail, 'password' => $password,
                'role' => 'accommodation', 'is_active' => true,
            ]));
            $property = Property::withoutEvents(fn () => Property::create([
                'name' => $propertyName, 'address' => $propertyName, 'code' => $propertyCode,
                'is_active' => true, 'total_rooms' => 1, 'rent_single' => 200, 'status' => 'unavailable',
            ]));
            $tenant = Tenant::withoutEvents(fn () => Tenant::create([
                'first_name' => 'Renewal Test', 'family_name' => 'Tenant', 'property_id' => $property->id, 'email' => $tenantEmail,
                'contract_type' => 'fixed_term', 'contract_start' => $today->copy()->subMonthsNoOverflow(9)->toDateString(),
                'contract_end' => $end->toDateString(), 'current_status' => 'active', 'weekly_rent_nzd' => 200,
                'bond_paid_nzd' => 350.50,
            ]));

            return [$staff, $tenant];
        });
        $previousPdf = Barryvdh\DomPDF\Facade\Pdf::loadHTML('<p>Previous agreement test fixture. No executed agreement.</p>')->output();
        $renewalPdf = Barryvdh\DomPDF\Facade\Pdf::loadHTML('<p>Renewal agreement test fixture. No executed agreement.</p>')->output();
        $path = "tenants/{$tenant->id}/nldljb-previous-fixture.pdf";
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
    if ($mode === 'invite') {
        $staff = $staffQuery()->sole();
        $check($tenant->email === $tenantEmail && ! $record->decision
            && $record->check_in_on->toDateString() > now('Pacific/Auckland')->toDateString(), 'Unexpected fixture decision or schedule');
        $record->forceFill(['automatic_email' => false])->saveQuietly();
        // Process-local only. The real controller runs with an in-memory email transport.
        config(['mail.default' => 'array']);
        $messages = [];
        Event::listen(MessageSent::class, function (MessageSent $event) use (&$messages) {
            $messages[] = $event->message;
        });
        $request = Request::create("/portal/accommodation/move-out/{$record->id}/advance", 'POST', [
            'action' => 'renew', 'notes' => 'Synthetic tenant requested renewal.',
        ]);
        $request->setUserResolver(fn () => $staff);
        // Attach the session used by the controller's redirect and flash response.
        $app['session']->driver('array')->start();
        $app->instance('session.store', $app['session']->driver('array'));
        $request->setLaravelSession($app['session.store']);
        app(MoveOutController::class)->advance($request, $record, app(MoveOutWorkflow::class));
        $check(count($messages) === 1 && $messages[0]->getTo()[0]->getAddress() === $tenantEmail, 'Renewal email recipient');
        $check(preg_match('~https://staging\.epathways\.co\.nz/apply/tenancy-renewal/[A-Za-z0-9]{64}~', $messages[0]->getTextBody(), $match) === 1,
            'Private renewal form link missing');
        $check(! str_contains($record->events()->where('action', 'renew')->sole()->details['email']['body'], $match[0]), 'Private link was stored in history');
        echo json_encode(['formUrl' => $match[0]], JSON_THROW_ON_ERROR);
        exit;
    }

    $check($mode === 'verify' && $record->decision === 'renewal' && $record->closed_at !== null, 'Renewal completion missing');
    $form = PreTenancyForm::where('renewal_move_out_id', $record->id)->sole();
    $check($record->renewal_form_id === $form->id && $form->property_address === $propertyName, 'Form linkage or property mismatch');
    $check($tenant->current_status === 'active' && (float) $tenant->bond_paid_nzd === 350.50, 'Active status or bond changed');
    $check(Tenant::where('property_id', $property->id)->count() === 1, 'Duplicate tenant created');
    $check(! AccommodationMoveOut::pendingRenewals()->whereKey($record->id)->exists(), 'Completed renewal still counted');
    $completed = $record->events()->where('action', 'complete_renewal')->sole();
    $documents = $tenant->documents()->where('category', 'tenancy_agreement')->get();
    $check($documents->count() === 2 && $documents->firstWhere('name', $renewalName)?->id === $completed->details['tenant_document_id']
        && $documents->contains('name', $previousName), 'Tenant agreement documents or Move-Out reference missing');
    foreach ($documents as $document) {
        $check(Storage::disk('tenant_private')->exists($document->path), 'Agreement PDF missing from private storage');
    }
    echo "PASS: migrated staging, one linked form, original tenant and bond, completed history and both private PDFs.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Renewal staging fixture failed in {$mode} (".$error::class.").\n");
    if ($error instanceof RuntimeException && $error::class === RuntimeException::class) {
        fwrite(STDERR, $error->getMessage()."\n");
    }
    exit(1);
}
