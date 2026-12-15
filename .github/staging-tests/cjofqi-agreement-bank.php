<?php

use App\Models\PreTenancyForm;
use App\Models\User;
use Illuminate\Support\Facades\DB;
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

$email = "qa-cjofqi-staff-{$run}@example.test";
$applicantEmail = "qa-cjofqi-applicant-{$run}@example.test";
$applicant = 'Synthetic Primary Applicant';
$holder = 'Synthetic Account Holder';
$number = '00-0000-0000000-00';
$role = User::ROLE_ACCOMMODATION;

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($email, $applicantEmail, $applicant, $role) {
            foreach (User::where('email', $email)->where('role', $role)->get() as $user) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            PreTenancyForm::where('email', $applicantEmail)->where('full_legal_name', $applicant)->delete();
        });
        echo "Synthetic application removed and temporary staging login disabled.\n";
        exit(0);
    }

    if ($mode !== 'setup' || ! hash_equals((string) getenv('QA_SOURCE_HASH'),
        hash_file('sha256', 'resources/views/agreements/flatmate/agreement.blade.php'))) {
        throw new RuntimeException('The staging agreement template does not match the expected version.');
    }

    $password = Str::random(56);
    DB::transaction(function () use ($email, $applicantEmail, $applicant, $holder, $number, $role, $password) {
        User::withoutEvents(fn () => User::create([
            'name' => 'Agreement QA Staff', 'email' => $email, 'password' => $password, 'role' => $role, 'is_active' => true,
        ]));
        PreTenancyForm::create([
            'email' => $applicantEmail, 'full_legal_name' => $applicant, 'submitted_at' => now(),
            'data' => [
                'main' => ['full_legal_name' => $applicant, 'email' => $applicantEmail],
                'has_additional_occupants' => true,
                'occupants' => [['full_name' => 'Synthetic Second Tenant', 'relationship' => 'Flatmate']],
                'bank' => ['account_name' => $holder, 'account_number' => $number],
            ],
        ]);
    });

    echo json_encode(compact('origin', 'email', 'password', 'applicant', 'applicantEmail', 'holder', 'number'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Agreement staging fixture failed ('.$error::class.').'.PHP_EOL);
    exit(1);
}
