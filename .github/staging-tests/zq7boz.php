<?php

use App\Models\AccommodationAgreement;
use App\Models\AccommodationAgreementEmail;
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
    || !preg_match('/^\d+-\d+$/D', $run ?: '') || ! method_exists(AccommodationAgreement::class, 'canSendSigningLinks')) exit(1);

$email = 'agreement-qa-'.$run.'@example.test';
$client = 'Agreement QA '.$run.' Adult One';
$code = 'QAZQ7-'.$run;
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
                    foreach (array_unique(array_filter($paths)) as $path) {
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

    if ($mode !== 'setup' || $user->exists() || $source->exists() || $property->exists()
        || ! hash_equals((string) getenv('INTAKE_HASH'), hash_file('sha256', 'app/Mail/AgreementSigningLink.php'))) exit(1);
    $recipients = ['qa-zq7boz-'.$run.'-adult-one@example.test', 'qa-zq7boz-'.$run.'-adult-two@example.test'];
    $password = Str::random(48);
    DB::transaction(function () use ($email, $password, $code, $client, $recipients) {
        User::withoutEvents(fn () => User::create([
            'name' => 'Accommodation Agreement QA', 'email' => $email, 'password' => $password,
            'role' => 'accommodation', 'is_active' => true,
        ]));
        $house = Property::withoutEvents(fn () => Property::create([
            'name' => 'Synthetic Agreement QA', 'address' => 'Synthetic Agreement QA '.$code,
            'code' => $code, 'is_active' => true, 'total_rooms' => 2, 'status' => 'unavailable',
        ]));
        PreTenancyForm::create([
            'reference' => $code, 'full_legal_name' => $client, 'email' => $recipients[0],
            'property_address' => $house->address, 'submitted_at' => now(), 'data' => ['qa_second_recipient' => $recipients[1]],
        ]);
    });

    // Use an isolated transport and synchronous dispatch only in this process.
    config(['mail.default' => 'array', 'queue.default' => 'sync', 'cache.default' => 'array']);
    $account = $user->sole();
    $form = $source->sole();
    $house = $property->sole();
        $qaSignatory = new class extends User {
            public function signatureDataUriTrimmed(): ?string
            {
                $image = imagecreatetruecolor(400, 72);
                imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
                imagestring($image, 5, 14, 22, 'SYNTHETIC STAGING QA', imagecolorallocate($image, 0, 0, 0));
                ob_start();
                imagepng($image);

                return 'data:image/png;base64,'.base64_encode(ob_get_clean());
            }
        };
        $qaSignatory->id = $account->id;
        app()->instance(AgreementTerms::class, new class($qaSignatory) extends AgreementTerms {
            public function __construct(private User $qaSignatory) {}
            public function signatory(): ?User { return $this->qaSignatory; }
        });
        $terms = [
            'property_id' => $house->id,
            'notes' => 'STAGING QA ONLY. Synthetic record without legal effect.',
            'subtenants' => [
                ['first_name' => 'Agreement QA '.$run, 'last_name' => 'Adult One', 'dob' => '1980-02-03', 'email' => $form->email],
                ['first_name' => 'Synthetic', 'last_name' => 'Adult Two', 'dob' => '1983-06-07', 'email' => $form->data['qa_second_recipient']],
                ['first_name' => 'Synthetic', 'last_name' => 'Child One', 'dob' => '2014-08-09'],
                ['first_name' => 'Synthetic', 'last_name' => 'Child Two', 'dob' => '2018-10-11'],
            ],
            'tenancy' => ['commence_date' => '2027-01-11', 'move_in_date' => '2027-01-11', 'duration' => 2, 'duration_unit' => 'weeks', 'weekly_rent' => '350'],
        ];
        $controller = app(\App\Http\Controllers\Portal\AccommodationAgreementController::class);
        app('session')->start();

    $requestFor = function (array $input) use ($app, $account, $origin) {
        $request = \Illuminate\Http\Request::create($origin.'/portal/accommodation/forms/agreements', 'POST', $input);
        app('auth')->guard()->setUser($account);
        $request->setUserResolver(fn () => $account);
        $request->setLaravelSession(app('session')->driver());
        $app->instance('request', $request);
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('request');
        return $request;
    };
    $transport = app('mail.manager')->mailer('array')->getSymfonyTransport();
    $check = function (array $expected, array $addresses) use ($transport) {
        if ($transport->messages()->count() !== count($expected)) throw new RuntimeException('Wrong invitation count.');
        $preview = null;
        foreach ($transport->messages() as $index => $sent) {
            $message = $sent->getOriginalMessage();
            $html = $message->getHtmlBody();
            $doc = new DOMDocument;
            $doc->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
            $anchors = iterator_to_array($doc->getElementsByTagName('a'));
            if (count($anchors) !== 2 || count(array_filter($anchors, fn ($a) => $a->getAttribute('href') === $expected[$index])) !== 2
                || count($message->getTo()) !== 1 || $message->getTo()[0]->getAddress() !== $addresses[$index]) {
                throw new RuntimeException('Wrong recipient or signing URL.');
            }
            $preview ??= str_replace($expected[$index], '[staging signing link omitted]', $html);
        }
        $transport->flush();
        return $preview;
    };

    $input = ['agreement_type' => 'transient_flatmate', 'source' => 'general', 'source_id' => $form->id, 'data' => $terms];
    $controller->generate($requestFor($input), app(\App\Services\OnboardingTransitionService::class));
    $agreement = $form->agreements()->where('created_by', $account->id)->sole();
    if ($agreement->data['signer_indexes'] !== [0, 1]) throw new RuntimeException('Unexpected signer set.');
    $initial = [$agreement->signingUrl(0), $agreement->signingUrl(1)];
    $initialPreview = $check($initial, $recipients);

    $requestFor([]);
    $controller->resend($agreement);
    $resendPreview = $check($initial, $recipients);

    $terms['notes'] = 'STAGING QA ONLY. Revised synthetic agreement.';
    $controller->revise($requestFor(['version' => 1, 'data' => $terms]), $agreement);
    $agreement->refresh();
    $revised = [$agreement->signingUrl(0), $agreement->signingUrl(1)];
    if ($revised === $initial) throw new RuntimeException('The revised invitations reused the old signing links.');
    $check($revised, $recipients);

    $older = $agreement->replicate();
    $data = $agreement->data;
    unset($data['signer_indexes'], $data['revisions'], $data['revision']);
    $data['subtenants'] = [$data['subtenants'][0]];
    $older->forceFill(['data' => $data, 'client_name' => 'Synthetic older QA agreement', 'signing_token' => Str::random(48),
        'created_at' => now()->subMonths(2), 'sent_at' => now()->subMonths(2), 'viewed_at' => null])->save();
    $requestFor([]);
    $controller->resend($older);
    $legacy = $older->refresh()->signingUrl();
    $legacyPreview = $check([$legacy], [$recipients[0]]);

    $histories = AccommodationAgreementEmail::whereIn('accommodation_agreement_id', [$agreement->id, $older->id])->get();
    if ($histories->count() !== 7 || $histories->contains(fn ($row) => $row->status !== 'sent' || ! $row->transport_message_id)) {
        throw new RuntimeException('Email history does not reconcile.');
    }

    echo json_encode(compact('origin', 'email', 'password', 'client', 'initial', 'revised', 'legacy', 'initialPreview', 'resendPreview', 'legacyPreview')
        + ['id' => $agreement->id, 'olderId' => $older->id], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging setup failed in '.$mode.' ('.$error::class.') at '.basename($error->getFile()).':'.$error->getLine().PHP_EOL);
    exit(1);
}
