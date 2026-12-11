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

    if (in_array($mode, ['issue', 'revise'], true)) {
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
        if ($mode === 'issue') {
            if ($form->agreements()->exists()) exit(1);
            $input = ['agreement_type' => 'transient_flatmate', 'source' => 'general', 'source_id' => $form->id, 'data' => $terms];
        } else {
            $agreement = $form->agreements()->where('created_by', $account->id)->sole();
            if ($agreement->data['revision'] ?? null) exit(1);
            $terms['notes'] = 'STAGING QA ONLY. Revised test agreement.';
            $input = ['version' => 1, 'data' => $terms];
        }
        $request = \Illuminate\Http\Request::create($origin.'/portal/accommodation/forms/agreements', 'POST', $input);
        app('auth')->guard()->setUser($account);
        $request->setUserResolver(fn () => $account);
        $request->setLaravelSession(app('session')->driver());
        $app->instance('request', $request);
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('request');

        if ($mode === 'issue') {
            $controller->generate($request, app(\App\Services\OnboardingTransitionService::class));
            $created = $form->agreements()->where('created_by', $account->id)->sole();
            if (! $created->hasIndividualSigners()) exit(1);
        } else {
            $controller->revise($request, $agreement);
            if (($agreement->fresh()->data['revision'] ?? null) !== 2) exit(1);
        }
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
            'property_address' => $house->address, 'submitted_at' => now(), 'data' => ['qa_second_recipient' => $recipients[1]],
        ]);
        return $house;
    });
    echo json_encode(compact('origin', 'email', 'password', 'client', 'recipients') + ['property' => $house->id], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Staging fixture failed in '.$mode.' ('.$exception::class.') at '.basename($exception->getFile()).':'.$exception->getLine().".\n");
    if ($exception instanceof TypeError) {
        $message = preg_replace('/[a-zA-Z0-9._+%-]+@[a-zA-Z0-9.-]+/', '[email omitted]', $exception->getMessage());
        fwrite(STDERR, substr($message, 0, 400)."\n");
    }
    exit(1);
}
