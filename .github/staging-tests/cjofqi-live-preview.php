<?php

use App\Http\Controllers\Portal\AccommodationAgreementController;
use App\Models\PreTenancyForm;
use App\Models\User;
use App\Services\Accommodation\AgreementBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

if (realpath(getcwd()) !== '/var/www/epathways-production') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$marker = json_decode(file_get_contents('.deployment-source.json'), true, flags: JSON_THROW_ON_ERROR);
if (rtrim(config('app.url'), '/') !== 'https://luvep.com'
    || ($marker['commit'] ?? null) !== getenv('QA_MERGE_SHA')
    || ($marker['repository'] ?? null) !== 'ghamaypepito/luvep') {
    fwrite(STDERR, "Production is not serving the expected merge commit.\n");
    exit(1);
}

$step = 'start the rolled-back test transaction';
try {
    DB::beginTransaction();
    try {
        $form = PreTenancyForm::create([
            'full_legal_name' => 'Synthetic Primary Applicant',
            'email' => 'qa-cjofqi-live@example.test',
            'submitted_at' => now(),
            'data' => [
                'main' => ['full_legal_name' => 'Synthetic Primary Applicant'],
                'has_additional_occupants' => true,
                'occupants' => [['full_name' => 'Synthetic Second Tenant']],
                'bank' => ['account_name' => 'Synthetic Account Holder', 'account_number' => '00-0000-0000000-00'],
            ],
        ]);
        $staff = new User(['role' => 'accommodation', 'is_active' => true]);
        $data = app(AgreementBuilder::class)->prefill('general', $form->id);
        $controller = app(AccommodationAgreementController::class);
        $types = [
            'whole_property' => 'Whole Property Tenancy Agreement',
            'transient_flatmate' => 'Transient Flatmate Agreement',
            'standard_flatmate' => 'Standard Long-Term Payment Structure',
        ];

        foreach ($types as $type => $marker) {
            $step = $type;
            $step = $type.' request creation';
            $request = Request::create('/portal/accommodation/forms/agreements/preview', 'POST', [
                'agreement_type' => $type, 'source' => 'general', 'source_id' => $form->id, 'data' => $data,
            ], server: ['HTTP_ACCEPT' => 'application/json']);
            $app->instance('request', $request);
            $request->setUserResolver(fn () => $staff);
            if (request()->user() !== $staff) {
                throw new RuntimeException('The synthetic staff user is not bound to the current request.');
            }
            $step = $type.' application preview';
            $payload = $controller->preview($request)->getData(true);
            $step = $type.' HTML verification';
            $document = new DOMDocument();
            $document->loadHTML($payload['html'], LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
            $xpath = new DOMXPath($document);
            $primary = $xpath->evaluate('string(//div[normalize-space(.)="Sub-Tenant 1 Details"]/following-sibling::table[1])');
            $secondary = $xpath->evaluate('string(//div[normalize-space(.)="Sub-Tenant 2 Details"]/following-sibling::table[1])');
            if (! str_contains($payload['html'], $marker) || ! str_contains($primary, 'Bank Details')
                || ! str_contains($primary, 'Synthetic Account Holder') || ! str_contains($primary, '00-0000-0000000-00')
                || ! str_contains($secondary, 'Relationship to Sub-Tenant 1') || str_contains($secondary, 'Bank Details')
                || str_contains($secondary, '00-0000-0000000-00') || isset($payload['data']['subtenants'][0]['bank_details'])) {
                throw new RuntimeException('Unexpected preview output.');
            }
            echo $type." passed. Both bank fields appeared only under Sub-Tenant 1.\n";
        }
    } finally {
        DB::rollBack();
    }
    if (PreTenancyForm::whereKey($form->id)->exists()) {
        throw new RuntimeException('Synthetic application still exists.');
    }
    echo "Synthetic test transaction rolled back. No agreement or email was generated.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Production smoke test failed during '.$step.' ('.$error::class.' at '.basename($error->getFile()).':'.$error->getLine().').'.PHP_EOL);
    exit(1);
}
