<?php

use App\Models\AccommodationAgreement;
use App\Models\PreTenancyForm;
use App\Models\Property;
use App\Models\User;
use App\Services\Accommodation\AgreementTerms;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$origin = 'https://staging.epathways.co.nz';
$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || !preg_match('/^\d+-\d+$/D', $run ?: '') || !method_exists(AccommodationAgreement::class, 'resolveSigningCredential')) exit(1);

$email = 'agreement-qa-'.$run.'@example.test';
$client = 'Agreement QA '.$run.' Adult One';
$code = 'QA397-'.$run;
$property = Property::where('code', $code)->where('name', 'Synthetic Agreement QA');
$user = User::where('email', $email);
$source = PreTenancyForm::where('full_legal_name', $client)->where('reference', $code);

try {
    if ($mode === 'cleanup') {
        if ($account = $user->first()) {
            $account->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
            DB::table('sessions')->where('user_id', $account->id)->delete();
            if ($form = $source->first()) {
                foreach ($form->agreements()->where('created_by', $account->id)->get() as $agreement) {
                    $paths = [$agreement->pdf_path, ...array_column($agreement->data['revisions'] ?? [], 'pdf_path')];
                    $agreement->delete();
                    foreach (array_filter($paths) as $path) {
                        if (!str_starts_with($path, 'accommodation-agreements/')) throw new RuntimeException;
                        Storage::disk('local')->delete($path);
                    }
                }
                $form->delete();
            }
        }
        if ($house = $property->first()) Property::withoutEvents(fn () => $house->delete());
        echo "Synthetic agreement and property removed. Temporary staff login disabled.\n";
        exit;
    }

    if ($mode === 'state') {
        $account = $user->sole();
        $agreement = $source->sole()->agreements()->where('created_by', $account->id)->sole();
        $events = $agreement->emails()->where('kind', 'signing_link')->orderBy('id')->pluck('status');
        echo json_encode([
            'id' => $agreement->id, 'version' => $agreement->data['revision'] ?? 1,
            'indexes' => $agreement->data['signer_indexes'], 'signers' => $agreement->signerProgress(),
            'links' => [$agreement->signingUrl(0), $agreement->signingUrl(1)],
            'historicalVersions' => count($agreement->data['revisions'] ?? []),
            'mailEvents' => $events,
            'previousSigners' => $agreement->data['revisions'][0]['signers'] ?? [],
        ], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($mode !== 'setup' || $user->exists() || $source->exists() || $property->exists()) exit(1);
    $recipients = explode('|', getenv('QA_RECIPIENTS') ?: '');
    if (count($recipients) !== 2 || strcasecmp($recipients[0], $recipients[1]) === 0) exit(1);
    foreach ($recipients as $recipient) {
        if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) exit(1);
    }
    if (!app(AgreementTerms::class)->signatory()?->signatureDataUriTrimmed()) {
        fwrite(STDERR, "The approved Exalt signatory has no usable signature in staging.\n");
        exit(1);
    }
    $password = Str::random(48);
    $house = DB::transaction(function () use ($email, $password, $code, $client, $recipients) {
        User::withoutEvents(fn () => User::create([
            'name' => 'Accommodation QA', 'email' => $email, 'password' => $password,
            'role' => 'accommodation', 'is_active' => true,
        ]));
        $house = Property::withoutEvents(fn () => Property::create([
            'name' => 'Synthetic Agreement QA', 'address' => 'Synthetic Agreement QA '.$code,
            'code' => $code, 'is_active' => true, 'total_rooms' => 2, 'status' => 'unavailable',
        ]));
        PreTenancyForm::create([
            'reference' => $code, 'full_legal_name' => $client, 'email' => $recipients[0],
            'property_address' => $house->address, 'submitted_at' => now(), 'data' => [],
        ]);
        return $house;
    });
    echo json_encode(compact('origin', 'email', 'password', 'client', 'recipients') + ['property' => $house->id], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Staging fixture failed in '.$mode.' ('.$exception::class.").\n");
    exit(1);
}
