<?php

use App\Models\PreTenancyForm;
use App\Models\Property;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}

$prefix = "qa-p7ajcn-{$run}";
$email = "{$prefix}-staff@example.test";
$legacy = "{$prefix}-legacy@example.test";
$single = "{$prefix}-single@example.test";
$multi = "{$prefix}-multi@example.test";
$property = "Synthetic QA Property {$run}";
$disk = Storage::disk('local');

function prepareSyntheticDirectory(string $directory): void
{
    $prefix = '/var/www/epathways-staging/storage/app/private/pre-tenancy-general/';
    if (! str_starts_with($directory, $prefix)
        || ! preg_match('/^\d+$/D', substr($directory, strlen($prefix)))
        || realpath($directory) !== $directory) {
        throw new RuntimeException('Refusing to change permissions outside the synthetic application directory.');
    }

    $output = [];
    exec('sudo -n /usr/bin/chown -Rh deploy:www-data -- '.escapeshellarg($directory).' 2>&1', $output, $status);
    if ($status !== 0) {
        throw new RuntimeException('Could not set ownership on the synthetic application directory.');
    }
}

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($disk, $email, $legacy, $single, $multi, $property, $prefix) {
            foreach (User::where('email', $email)->where('role', 'accommodation')->get() as $user) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }

            $forms = PreTenancyForm::whereIn('email', [$legacy, $single, $multi])->where('property_address', $property)
                ->whereNull('renewal_move_out_id')->get();
            foreach ($forms as $form) {
                $relativeDirectory = "pre-tenancy-general/{$form->id}";
                $directory = $disk->path($relativeDirectory);
                if (is_dir($directory)) {
                    prepareSyntheticDirectory($directory);
                    if (! $disk->deleteDirectory($relativeDirectory)) {
                        throw new RuntimeException('Synthetic document cleanup failed.');
                    }
                }
                $form->delete();
            }

            DB::table('accommodation_properties')->where('slug', $prefix)->where('name', $property)->delete();
        });
        echo "Removed staging applications, their private test documents, and the synthetic property. Disabled the temporary staff login.\n";
        exit(0);
    }

    if ($mode !== 'setup' || ! hash_equals((string) getenv('QA_PAGE_HASH'),
        hash_file('sha256', 'resources/js/pages/accommodation/PreTenancyForm.jsx'))
        || ! hash_equals((string) getenv('QA_SERVICE_HASH'),
            hash_file('sha256', 'app/Services/Accommodation/PreTenancyDocuments.php'))) {
        throw new RuntimeException('The expected pre-tenancy changes are not deployed.');
    }

    $password = Str::random(56);
    $legacyId = DB::transaction(function () use ($disk, $email, $password, $legacy, $property, $prefix) {
        Property::withoutEvents(fn () => Property::create(['name' => $property, 'slug' => $prefix, 'is_active' => true]));
        User::withoutEvents(fn () => User::create([
            'name' => 'Pre-Tenancy QA Staff', 'email' => $email, 'password' => $password,
            'role' => 'accommodation', 'is_active' => true,
        ]));
        $form = PreTenancyForm::create([
            'email' => $legacy, 'full_legal_name' => 'Synthetic Legacy Applicant',
            'property_address' => $property, 'submitted_at' => now(),
        ]);
        $path = "pre-tenancy-general/{$form->id}/legacy-id.pdf";
        if (! $disk->put($path, "%PDF-1.4\n% Synthetic legacy download fixture\n")) {
            throw new RuntimeException('The synthetic legacy attachment could not be stored.');
        }
        $directory = $disk->path(dirname($path));
        prepareSyntheticDirectory($directory);
        if (! chmod($directory, 02750) || ! chmod($disk->path($path), 0640)) {
            throw new RuntimeException('The synthetic legacy attachment could not be made readable by the staging web process.');
        }
        $form->update(['data' => ['main' => ['full_legal_name' => 'Synthetic Legacy Applicant'],
            'documents' => ['valid_id' => ['name' => 'legacy-id.pdf', 'path' => $path]]]]);

        return $form->id;
    });

    echo json_encode(compact('origin', 'email', 'password', 'legacyId', 'single', 'multi', 'property'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Pre-tenancy staging fixture failed ('.$error::class.' at '.basename($error->getFile()).':'.$error->getLine().').'.PHP_EOL);
    exit(1);
}
