<?php

use App\Models\AccommodationAgreement;
use App\Http\Controllers\Portal\AccommodationAgreementController;
use App\Models\Property;
use App\Models\Tenant;
use App\Services\Accommodation\AgreementTerms;
use App\Services\Accommodation\RentalInvoices;
use App\Services\Accommodation\WelcomePackages;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;

if (realpath(getcwd()) !== '/var/www/epathways-production') {
    throw new RuntimeException('Expected production directory.');
}
$release = json_decode(file_get_contents('.deployment-source.json'), true, 512, JSON_THROW_ON_ERROR);
if (($release['commit'] ?? null) !== 'c3a336ef9538cd1b5f3188154a9e60fce177d9df') {
    throw new RuntimeException('Expected the exact release for PR #379.');
}

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$database = $app['db']->connection();
if (! $database->getDatabaseName() || str_contains(strtolower($database->getDatabaseName()), 'stag')) {
    throw new RuntimeException('Expected the production application database.');
}
foreach (['accommodation_properties', 'accommodation_tenants', 'accommodation_agreements'] as $table) {
    $engine = $database->selectOne('select ENGINE as engine from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_NAME = ?', [$table]);
    if (strtolower($engine->engine ?? '') !== 'innodb') {
        throw new RuntimeException('Synthetic fixtures require transactional tables.');
    }
}

$dispatcher = Model::getEventDispatcher();
Model::unsetEventDispatcher();
$database->beginTransaction();
$agreementIds = [];
try {
    $property = Property::create(['name' => 'QA Sample House', 'address' => '10 Sample Road', 'is_active' => true]);
    $tenant = Tenant::create(['property_id' => $property->id, 'first_name' => 'QA', 'family_name' => 'Sample',
        'current_status' => 'active', 'weekly_rent_nzd' => 365, 'contract_start' => '2027-01-04']);
    $type = 'standard_flatmate';
    $agreementData = $app->make(AgreementTerms::class)->calculate([
        'property_id' => $property->id,
        'subtenants' => [['first_name' => 'QA', 'last_name' => 'Sample']],
        'tenancy' => ['weekly_rent' => '365.00', 'utility_option' => '2', 'bill_coordinator' => 'QA Sample',
            'commence_date' => '2027-01-04', 'move_in_date' => '2027-01-04', 'duration' => 12, 'duration_unit' => 'months'],
    ], agreementType: $type);
    $layout = new ReflectionMethod(AccommodationAgreementController::class, 'withCurrentLayout');
    $agreementData = $layout->invoke($app->make(AccommodationAgreementController::class), $agreementData, $type);
    $service = $app->make(RentalInvoices::class);
    $proof = [];
    foreach ([1095 => [], 1495 => ['kitchenware', 'grocery'], 1695 => ['kitchenware', 'grocery', 'bedding']] as $total => $selection) {
        $data = $agreementData;
        if ($selection !== []) {
            $data['welcome_packages'] = WelcomePackages::snapshot($selection);
        }
        $agreement = AccommodationAgreement::create(['tenant_id' => $tenant->id, 'property_id' => $property->id,
            'agreement_type' => $type, 'client_name' => 'QA Sample', 'property_address' => '10 Sample Road',
            'status' => AccommodationAgreement::STATUS_SIGNED, 'data' => $data]);
        $agreementIds[] = $agreement->id;
        $lines = $service->agreements($tenant)->firstWhere('id', $agreement->id)['lines'];
        $packages = array_values(array_filter($lines, fn ($line) => $line['group'] === 'package'));
        $expectedNames = array_column(WelcomePackages::snapshot($selection)['packages'], 'name');
        if (array_column($packages, 'description') !== $expectedNames) {
            throw new RuntimeException('Unexpected itemized packages for '.$total);
        }
        $invoice = $service->prepare($tenant, 'move-in', ['agreement_id' => $agreement->id,
            'issue_date' => '2026-12-26', 'lines' => $lines]);
        if ($invoice['total_cents'] !== 100 * $total || $invoice['move_in_subtotal'] !== 109500
            || $invoice['package_subtotal'] !== 100 * ($total - 1095)) {
            throw new RuntimeException('Unexpected totals for '.$total);
        }
        $proof['invoice-'.$total] = base64_encode(Pdf::loadView('invoices.exalt-rental', [
            'invoice' => $invoice, 'reference' => null,
        ])->setPaper('a4')->output());
    }
    $proof['agreement'] = base64_encode(Pdf::loadView('agreements.flatmate.agreement', [
        'agreementType' => $type, 'data' => $data,
        'titles' => [$type => 'Flat/House Sharing Agreement'], 'preview' => false,
    ])->setPaper('a4')->output());
} finally {
    $database->rollBack();
    if ($dispatcher !== null) {
        Model::setEventDispatcher($dispatcher);
    }
}

if (Property::whereKey($property->id)->exists() || Tenant::whereKey($tenant->id)->exists()
    || AccommodationAgreement::whereKey($agreementIds)->exists()) {
    throw new RuntimeException('Synthetic fixtures were not rolled back.');
}
echo json_encode($proof, JSON_THROW_ON_ERROR);
