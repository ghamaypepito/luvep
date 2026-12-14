<?php

use App\Http\Controllers\SchoolController;
use App\Models\School;
use App\Models\User;
use Illuminate\Http\Request;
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
    || !preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);

$name = 'School Access QA '.$run;
$path = "school-agreements/qa-312-{$run}.pdf";
$filename = 'synthetic-school-agreement.pdf';
$browserAccounts = [
    'admin' => "qa-312-admin-{$run}@example.test",
    'education' => "qa-312-education-{$run}@example.test",
];

try {
    if ($mode === 'cleanup') {
        School::where('name', $name)->where('agreement_path', $path)->delete();
        Storage::disk('local')->delete($path);
        foreach (User::whereIn('email', array_values($browserAccounts))->get() as $user) {
            $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        echo "Synthetic school and agreement removed; test logins disabled.\n";
        exit(0);
    }

    $files = ['app/Http/Controllers/SchoolController.php', 'resources/js/pages/admin/SchoolProfile.jsx', 'config/modules.php'];
    $hash = hash('sha256', implode('', array_map(fn ($file) => hash_file('sha256', $file), $files)));
    if ($mode !== 'setup' || !hash_equals((string) getenv('SCHOOL_HASH'), $hash)) throw new RuntimeException('Unexpected staging code.');

    $named = [
        'eireen@dimmigration.co' => 'admin',
        'dinah@luvep.com' => 'admin',
        'dev@dimmigration.co' => 'super_admin',
    ];
    $persisted = User::whereIn('email', array_keys($named))->get()->keyBy('email');
    $granted = User::where('school_agreement_access', true)->pluck('email')->map(fn ($email) => strtolower($email))->all();
    if (array_diff($granted, array_keys($named))) throw new RuntimeException('A grant exists outside the three named accounts.');

    $school = School::create(['name' => $name, 'country' => 'New Zealand', 'contacts' => [
        ['name' => 'Synthetic Schools Contact', 'email' => 'school-access-qa@example.test'],
    ], 'agreement_path' => $path, 'agreement_name' => $filename]);
    Storage::disk('local')->put($path, "%PDF-1.4\nSynthetic staging agreement only.\n%%EOF\n");
    $controller = app(SchoolController::class);
    $testedPersisted = 0;
    $approvedPreview = null;
    foreach ($named as $email => $role) {
        $user = $persisted->get($email);
        if ($user) {
            if (! $user->is_active || ! $user->school_agreement_access) throw new RuntimeException('Existing named staging account was not granted access.');
            $testedPersisted++;
        } else {
            // An in-memory stand-in leaves the staging roster and credentials unchanged.
            $user = (new User)->forceFill(['email' => $email, 'role' => $role, 'is_active' => true, 'school_agreement_access' => true]);
        }
        foreach (['/admin', '/portal/education'] as $base) {
            $url = "{$base}/schools/{$school->id}";
            $profile = Request::create($origin.$url.'/profile', 'GET', server: ['HTTP_X_INERTIA' => 'true']);
            $profile->setUserResolver(fn () => $user);
            $props = $controller->show($profile, $school->id)->toResponse($profile)->getData(true)['props'];
            if (($props['agreementUrl'] ?? null) !== $url.'/agreement' || ($props['school']['agreement_name'] ?? null) !== $filename
                || isset($props['school']['agreement_path']) || ($props['workspace']['school']['id'] ?? null) !== $school->id) {
                throw new RuntimeException('Named account could not see the protected section.');
            }

            if ($base === '/admin' && $approvedPreview === null) {
                $approvedPreview = [
                    'agreementUrl' => $props['agreementUrl'],
                    'agreementName' => $props['school']['agreement_name'],
                    'hasAgreement' => $props['hasAgreement'],
                    'canViewAgreement' => $props['canViewAgreement'],
                ];
            }
            $download = Request::create($origin.$url.'/agreement');
            $download->setUserResolver(fn () => $user);
            $response = $controller->downloadAgreement($download, $school->id);
            if ($response->getStatusCode() !== 200 || !str_contains($response->headers->get('Content-Disposition'), $filename)
                || !$response->headers->hasCacheControlDirective('no-store')) {
                throw new RuntimeException('Named account download was not served privately.');
            }
        }
    }
    $accounts = [];
    foreach ($browserAccounts as $role => $email) {
        $password = Str::random(48);
        User::withoutEvents(fn () => User::create([
            'name' => 'School Access QA', 'email' => $email, 'password' => $password,
            'role' => $role, 'is_active' => true,
        ]));
        $accounts[$role] = compact('email', 'password');
    }
    $id = $school->id;
    echo json_encode(compact('origin', 'name', 'id', 'filename', 'accounts', 'testedPersisted', 'approvedPreview'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging Schools fixture failed ('.$error::class.'): '.($error instanceof RuntimeException ? $error->getMessage() : 'unexpected error').PHP_EOL);
    exit(1);
}
