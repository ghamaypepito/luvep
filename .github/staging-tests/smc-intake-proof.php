<?php

use App\Models\Assessment;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\ResidentIntake;
use App\Models\User;
use App\Services\EmailAutomationService;
use App\Support\SmcIntakeDocuments;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$origin = 'https://staging.epathways.co.nz';
$run = getenv('STAGE_FIXTURE_RUN');
$mode = getenv('STAGE_FIXTURE_MODE');
if (rtrim((string) config('app.url'), '/') !== $origin || ! preg_match('/^\d+-\d+$/', $run ?: '')) {
    exit(1);
}

$first = 'Staging QA SMC';
$last = "WIXWDK {$run}";
$staffEmail = "qa-smc-staff-{$run}@example.test";
$applicantEmail = "qa-smc-applicant-{$run}@example.com";
$intakes = fn () => ResidentIntake::where('email', $applicantEmail)->where('first_name', $first)->where('last_name', $last);
$leads = fn () => Lead::where('email', $applicantEmail)->where('first_name', $first)->where('last_name', $last);
$keys = ['smc_resident_declaration', 'smc_applicant_photo', 'smc_applicant_police', 'smc_partner_photo', 'smc_partner_passport', 'smc_partner_police'];
$step = 'verify staging environment';
$assert = static function (bool $condition, string $message): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
};

try {
    if ($mode === 'cleanup') {
        $paths = [];
        DB::transaction(function () use ($staffEmail, $intakes, $leads, &$paths) {
            User::where('email', $staffEmail)->first()?->forceFill([
                'is_active' => false, 'remember_token' => null, 'password' => Str::random(56),
            ])->saveQuietly();
            foreach ($leads()->withTrashed()->get() as $lead) {
                LeadDocument::where('lead_id', $lead->id)->delete();
                $lead->forceDeleteQuietly();
            }
            foreach ($intakes()->get() as $intake) {
                foreach ($intake->document_files ?? [] as $entries) {
                    foreach ((array) $entries as $path) {
                        if (is_string($path) && str_starts_with($path, "resident-intakes/{$intake->intake_id}/")) {
                            $paths[] = $path;
                        }
                    }
                }
                Assessment::where('intakeable_type', ResidentIntake::class)->where('intakeable_id', $intake->id)->delete();
                $intake->deleteQuietly();
            }
        });
        foreach ($paths as $path) {
            if (! Storage::disk('local')->delete($path)) {
                throw new RuntimeException('Test upload cleanup did not finish.');
            }
        }
        echo "Removed the synthetic intake, case and files and disabled the temporary manager.\n";
        exit;
    }

    if ($mode !== 'setup') {
        exit(1);
    }
    $assert(! $intakes()->exists() && ! $leads()->withTrashed()->exists()
        && ! User::withTrashed()->where('email', $staffEmail)->exists(), 'Fixture already exists.');

    // Suppress communications in this CLI process only. Real browser requests are read-only.
    config(['session.driver' => 'array']);
    Queue::fake();
    Mail::fake();
    app()->instance(EmailAutomationService::class, new class extends EmailAutomationService {
        public function __construct() {}
        public function fire(string $eventKey, Lead $lead, array $context = [], array $attachments = []): bool
        {
            return false;
        }
    });

    $kernel = app(Kernel::class);
    $cookies = [];
    $token = null;
    $send = function (string $method, string $path, array $input = [], array $uploads = []) use ($kernel, $origin, &$cookies, &$token) {
        $attributes = ['HTTP_ACCEPT' => 'text/html, application/xhtml+xml', 'HTTP_X_INERTIA' => 'true',
            'HTTP_REFERER' => $origin.'/resident-interest'];
        if ($token !== null) {
            $attributes['HTTP_X_CSRF_TOKEN'] = $token;
        }
        $request = Request::create($origin.$path, $method, $input, $cookies, $uploads, $attributes);
        $request->headers->set('X-Inertia-Version', app(\App\Http\Middleware\HandleInertiaRequests::class)->version($request) ?? '');
        $response = $kernel->handle($request);
        if ($request->hasSession()) {
            $token = $request->session()->token();
        }
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = $cookie->getValue();
        }
        return $response;
    };

    $step = 'prepare synthetic upload bytes';
    $temporary = [];
    $uploads = [];
    foreach ($keys as $key) {
        $path = tempnam(sys_get_temp_dir(), 'qa-smc-');
        $assert($path !== false, 'Could not create synthetic file.');
        $temporary[] = $path;
        if (SmcIntakeDocuments::categories()[$key]['photo'] ?? false) {
            $image = imagecreatetruecolor(16, 16);
            imagejpeg($image, $path);
            $uploads[$key][] = new UploadedFile($path, "{$key}.jpg", 'image/jpeg', UPLOAD_ERR_OK, true);
        } else {
            file_put_contents($path, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
            $uploads[$key][] = new UploadedFile($path, "{$key}.pdf", 'application/pdf', UPLOAD_ERR_OK, true);
        }
    }

    $step = 'submit the test intake through its upload endpoint';
    try {
        $assert($send('GET', '/resident-interest')->getStatusCode() === 200, 'Public intake did not load.');
        $response = $send('POST', '/resident-interest', [
            'terms_accepted' => '1', 'first_name' => $first, 'last_name' => $last, 'dob' => '1990-01-01',
            'nationality' => 'New Zealand', 'email' => $applicantEmail, 'phone' => '+64210000000',
            'passport_number' => 'WIXWDK-QA', 'passport_expiry' => '2030-01-01', 'issuing_country' => 'New Zealand',
            'current_visa_type' => 'AEWV', 'current_visa_expiry' => '2028-01-01', 'nz_arrival_date' => '2022-01-01',
            'job_title' => 'Synthetic QA role', 'employment_start' => '2022-02-01', 'employment_type' => 'Permanent full-time',
            'hourly_rate' => '45.00', 'highest_qualification' => 'bachelor', 'nz_skilled_years' => '2',
            'total_skilled_years' => '7', 'english_evidence' => 'Qualification(s)', 'include_family' => 'Yes',
            'family_members' => [['full_name' => 'Synthetic QA Partner', 'relationship' => 'Spouse / partner', 'dob' => '1991-02-01']],
        ], ['document_files' => $uploads]);
        $assert(in_array($response->getStatusCode(), [302, 303], true), 'Intake upload did not redirect.');
    } finally {
        foreach ($temporary as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
    $intake = $intakes()->sole();
    $actual = array_keys($intake->document_files ?? []);
    $assert(count($actual) === count($keys) && array_diff($keys, $actual) === [], 'Unexpected intake designations.');
    foreach ($keys as $key) {
        $paths = $intake->document_files[$key];
        $assert(count($paths) === 1 && Storage::disk('local')->exists($paths[0]), 'An uploaded file was missing.');
        $storedPath = Storage::disk('local')->path($paths[0]);
        // This fixture runs under the deploy account. Give the web process's
        // existing storage group read access to these synthetic files only.
        $webGroup = filegroup(storage_path('app/private'));
        $assert($webGroup !== false, 'The private storage group could not be read.');
        foreach ([dirname($storedPath) => 02750, $storedPath => 0640] as $item => $permissions) {
            if (filegroup($item) !== $webGroup) {
                $assert(chgrp($item, $webGroup), 'The fixture could not use the private storage group.');
            }
            $assert(chmod($item, $permissions), 'The fixture permissions could not be applied.');
        }
    }
    fwrite(STDERR, "PASS: six synthetic files saved under their individual applicant and partner keys.\n");

    $step = 'convert that intake using the staff route';
    $password = Str::random(48);
    $staff = User::createQuietly(['name' => 'Staging QA Immigration Manager', 'email' => $staffEmail,
        'password' => $password, 'role' => 'immigration_manager', 'is_active' => true]);
    Auth::guard()->setUser($staff);
    $assessmentId = Assessment::where('intakeable_type', ResidentIntake::class)->where('intakeable_id', $intake->id)->value('id');
    $response = $send('POST', '/portal/immigration/assessments/'.($assessmentId ?? $intake->id).'/convert-to-case', [
        'intake_type' => 'resident', 'intake_id' => $intake->id,
    ]);
    $assert(in_array($response->getStatusCode(), [302, 303], true), 'Case conversion did not redirect.');
    $lead = $leads()->sole();
    $assert($lead->is_immigration_case && $intake->fresh()->status === 'Engaged', 'The intake was not converted.');
    $documents = LeadDocument::where('lead_id', $lead->id)->pluck('file_path', 'checklist_key')->all();
    $assert(count($documents) === count($keys), 'The case document count was incorrect.');
    foreach ($keys as $key) {
        $assert(($documents[$key] ?? null) === $intake->document_files[$key][0], 'A document designation was lost on import.');
    }
    fwrite(STDERR, "PASS: case conversion retained the exact six upload designations and stored files.\n");
    echo json_encode(['origin' => $origin, 'email' => $staffEmail, 'password' => $password,
        'intakeId' => $intake->id, 'leadId' => $lead->id], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    $detail = $error instanceof RuntimeException && get_class($error) === RuntimeException::class ? ' '.$error->getMessage() : '';
    fwrite(STDERR, "SMC fixture failed during {$step} (".get_class($error).").{$detail}\n");
    exit(1);
}
