<?php

use App\Models\AccommodationAgreement;
use App\Models\Property;
use App\Models\Tenant;
use App\Services\Accommodation\AgreementTerms;
use App\Services\Accommodation\RentalInvoices;
use App\Services\Accommodation\WelcomePackages;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Console\Kernel;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    throw new RuntimeException('Expected staging directory.');
}

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$database = $app['db']->connection();
if (! $database->getDatabaseName() || ! str_contains(strtolower($database->getDatabaseName()), 'stag')) {
    throw new RuntimeException('Expected an isolated staging database.');
}
$controller = file_get_contents('app/Http/Controllers/Portal/AccommodationAgreementController.php');
if (! str_contains($controller, "\$data['welcome_packages_after_house_rules'] = true")) {
    throw new RuntimeException('The candidate is not deployed to staging yet.');
}

$database->beginTransaction();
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
    $agreementData['layout_version'] = AccommodationAgreement::LAYOUT_EXALT_2026_11;
    $agreementData['welcome_packages_after_house_rules'] = true;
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
        $lines = $service->agreements($tenant)->firstWhere('id', $agreement->id)['lines'];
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
    echo json_encode($proof, JSON_THROW_ON_ERROR);
} finally {
    $database->rollBack();
}
