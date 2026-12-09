<?php

use App\Http\Controllers\Immigration\EmployerPortalController;
use App\Http\Controllers\Portal\ImmigrationEmployerController;
use App\Models\ImmigrationEmployer;
use App\Models\User;
use App\Services\Immigration\EmployerEngagementDocuments;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// Execute only on the deployed staging working directory. The deployment
// job independently compares the two configured databases before it syncs.
if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    fwrite(STDERR, "Unexpected destination.\n");
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
if (rtrim((string) config('app.url'), '/') !== $origin
    || DB::connection()->getDatabaseName() !== 'epathways_staging') {
    fwrite(STDERR, "Staging URL is unverified. No accounts created.\n");
    exit(1);
}

function check(bool $condition, string $step): void
{
    if (! $condition) {
        throw new RuntimeException($step);
    }
}

function send(string $origin, CookieJar $cookies, string $method, string $path, array $body = [], array $headers = []): Response
{
    return Http::withOptions(['allow_redirects' => false, 'cookies' => $cookies])
        ->timeout(30)->withHeaders($headers)->send($method, $origin.$path, $body ? ['form_params' => $body] : []);
}

function csrf(string $origin, CookieJar $cookies, string $path): string
{
    $page = send($origin, $cookies, 'GET', $path);
    check($page->successful() && preg_match('/<meta name="csrf-token" content="([^"]+)"/', $page->body(), $matches) === 1, 'read CSRF token');

    return $matches[1];
}

function login(string $origin, CookieJar $cookies, string $email, string $password, string $home): string
{
    $token = csrf($origin, $cookies, '/login');
    $response = send($origin, $cookies, 'POST', '/login', ['email' => $email, 'password' => $password], ['X-CSRF-TOKEN' => $token]);
    check($response->redirect() && str_ends_with($response->header('Location'), $home), 'sign in to the expected staging portal');

    return csrf($origin, $cookies, $home);
}

function sessionRequest(string $path, User $actor): Request
{
    $request = Request::create(rtrim((string) config('app.url'), '/').$path, 'POST');
    $request->setLaravelSession(app('session')->driver('array'));
    $request->session()->start();
    $request->setUserResolver(fn () => $actor);
    Auth::setUser($actor);
    app()->instance('request', $request);
    app('redirect')->setSession($request->session());

    return $request;
}

$expected = json_decode(base64_decode(getenv('EMPLOYER_QA_HASHES') ?: '', true) ?: '{}', true, flags: JSON_THROW_ON_ERROR);
$files = [
    'app/Http/Controllers/Immigration/EmployerPortalController.php',
    'app/Http/Controllers/Portal/ImmigrationEmployerController.php',
    'app/Mail/EmployerEngagementDocumentsMail.php',
    'app/Services/Immigration/EmployerEngagementDocuments.php',
];
foreach ($files as $path) {
    check(hash_equals($expected[$path] ?? '', hash_file('sha256', $path)), 'confirm deployed Employer mail code');
}

$mailer = config('mail.mailers.'.config('mail.default'), []);
$smtpUrl = (string) ($mailer['url'] ?? '');
$smtpHost = strtolower((string) (parse_url($smtpUrl, PHP_URL_HOST) ?: ($mailer['host'] ?? '')));
check(($mailer['transport'] ?? null) === 'smtp' && ! in_array($smtpHost, ['', 'localhost', '127.0.0.1', '::1'], true),
    'staging has an active external SMTP transport');

$id = strtolower(Str::random(10));
$employerEmail = strtolower((string) getenv('EMPLOYER_QA_EMAIL'));
check(filter_var($employerEmail, FILTER_VALIDATE_EMAIL) !== false && str_contains($employerEmail, '+p244mxflnz9s@'),
    'use the single approved test mailbox alias');
$staff = null;
$employer = null;
$privateFiles = sys_get_temp_dir().'/employer-qa-pdf-'.$id;
check(mkdir($privateFiles, 0700), 'create a private directory for synthetic PDFs');
config(['filesystems.disks.employer_private.root' => $privateFiles]);
$failed = false;
$step = 'start the synthetic employer workflow';

try {
    $step = 'provision and sign in as the temporary staff account';
    $staffSecret = Str::random(40);
    $staff = User::create([
        'name' => 'STAGING QA Adviser',
        'email' => "employer-qa-staff-{$id}@example.test",
        'role' => User::ROLE_IMMIGRATION_MANAGER,
        'is_active' => true,
        'password' => $staffSecret,
        'module_permissions' => ['employer_portal_invitation'],
        'iaa_licence_number' => 'STAGING-QA',
        'iaa_licence_type' => 'full',
        'iaa_licence_expiry' => now()->addDay()->toDateString(),
    ]);
    $staffCookies = new CookieJar;
    $staffToken = login($origin, $staffCookies, $staff->email, $staffSecret, '/portal/immigration/dashboard');
    unset($staffSecret);

    $owners = '/portal/immigration/employers';
    $checks = '/portal/immigration/employer-job-checks';
    $staffHeaders = ['X-CSRF-TOKEN' => $staffToken, 'Referer' => $origin.$owners];
    $step = 'create the synthetic employer and request portal access';
    $company = 'STAGING QA ONLY - Employer ${marker}';
    check(send($origin, $staffCookies, 'POST', $checks.'/employers', [
        'legal_name' => $company, 'employer_identifier' => 'STAGING-QA-'.$id,
        'contact_name' => 'STAGING QA Employer', 'contact_email' => $employerEmail,
    ], $staffHeaders)->redirect(), 'create the synthetic employer');
    $employer = ImmigrationEmployer::where('employer_identifier', 'STAGING-QA-'.$id)->sole();
    check(send($origin, $staffCookies, 'POST', $owners.'/'.$employer->id.'/request-access', [], $staffHeaders)->redirect(), 'request portal access');
    check($employer->fresh()->portal_requested_at !== null, 'persist the access request');

    $step = 'generate the employer credentials and verify the credentials email';
    $invitations = '/admin/portal-invitations/employers';
    $generate = $invitations.'/'.$employer->id.'/generate';
    $inviteRequest = sessionRequest($generate, $staff);
    app(EmployerPortalController::class)->generate($inviteRequest, $employer->id);
    check(str_contains((string) $inviteRequest->session()->get('success'), 'sent to the mail service'), 'verify SMTP accepted the credentials');
    $credential = json_decode(Crypt::decryptString($inviteRequest->session()->get('employer_credentials')), true, flags: JSON_THROW_ON_ERROR);
    check(($credential['email'] ?? null) === $employerEmail && ! empty($credential['password']), 'verify synthetic credentials');
    $employerPassword = $credential['password'];
    unset($credential);


    $step = 'create the Job Check, set fees and issue the engagement and invoice';
    check(send($origin, $staffCookies, 'POST', $checks, ['employer_id' => $employer->id, 'role_title' => 'STAGING QA Butcher', 'assigned_to' => $staff->id], $staffHeaders)->redirect(), 'create the Job Check');
    $job = $employer->jobChecks()->sole();
    $base = $checks.'/'.$job->id;
    check(send($origin, $staffCookies, 'PATCH', $base.'/engagement-pricing', [
        'professional_fee' => '800.00', 'inz_fee' => '735.00', 'advertising_fee' => '180.00', 'include_gst' => '1',
    ], $staffHeaders)->redirect(), 'save the fee draft');
    check($job->fresh()->engagementTotals() === ['subtotal_cents' => 171500, 'gst_cents' => 12000, 'total_cents' => 183500], 'verify GST and total');
    $controller = app(ImmigrationEmployerController::class);
    $documents = app(EmployerEngagementDocuments::class);
    $issue = sessionRequest($base.'/engagement', $staff);
    $issue->replace([
        'adviser_id' => $staff->id, 'issued_date' => now('Pacific/Auckland')->toDateString(),
        'due_date' => now('Pacific/Auckland')->addWeek()->toDateString(),
    ]);
    $controller->issueEngagement($issue, $job->id, $documents);
    $pack = $job->engagements()->sole();
    check($pack->agreement_document_id && $pack->invoice_document_id, 'verify both issued PDFs');

    $step = 'verify the document email and its invoice and agreement attachments';
    $emailPath = $base.'/engagement/email';
    app(ImmigrationEmployerController::class)->emailEngagement(sessionRequest($emailPath, $staff), $job->id, app(EmployerEngagementDocuments::class));
    $hashes = [
        'agreement' => hash('sha256', $documents->bytes($pack->agreement_document_id)),
        'invoice' => hash('sha256', $documents->bytes($pack->invoice_document_id)),
    ];


    $step = 'sign in as the test employer, open the PDFs, sign and download the signed copy';
    $clientCookies = new CookieJar;
    $clientHome = '/portal/employer/dashboard';
    login($origin, $clientCookies, $employerEmail, $employerPassword, $clientHome);
    unset($employerPassword);
    $packPath = '/portal/employer/engagements/'.$pack->id;
    $portal = app(EmployerPortalController::class);
    $review = sessionRequest($packPath.'/agreement', $employer->portalAccount()->sole());
    foreach (['agreement', 'invoice'] as $kind) {
        $pdf = $portal->engagementPdf($review, $pack->id, $kind, $documents);
        check($pdf->isSuccessful() && str_starts_with($pdf->getContent(), '%PDF-'), 'open the issued '.$kind);
    }
    $image = imagecreatetruecolor(240, 70);
    imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
    imagestring($image, 5, 10, 30, 'STAGING QA ONLY', imagecolorallocate($image, 0, 0, 0));
    ob_start();
    imagepng($image);
    $signature = 'data:image/png;base64,'.base64_encode(ob_get_clean());
    $review->replace([
        'signer_name' => 'STAGING QA ONLY', 'signer_title' => 'Synthetic Test Director',
        'signature_data' => $signature, 'terms_accepted' => '1',
    ]);
    $portal->signEngagement($review, $pack->id, $documents);
    check($pack->fresh()->signed_at !== null, 'verify the persisted signature');
    $signed = $portal->engagementPdf($review, $pack->id, 'signed', $documents);
    check($signed->isSuccessful() && str_starts_with($signed->getContent(), '%PDF-'), 'open the signed PDF');
    $step = 'email the signed agreement and original invoice';
    app(ImmigrationEmployerController::class)->emailEngagement(sessionRequest($emailPath, $staff), $job->id, $documents);
    $hashes['signed'] = hash('sha256', $signed->getContent());
    echo json_encode(['marker' => 'p244mxflnz9s', 'number' => $pack->invoiceNumber(), 'hashes' => $hashes], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, "Staging Employer smoke check stopped at: {$step} (".get_class($exception).").\n");
    $failed = true;
} finally {
    foreach ([$staff, $employer?->portalAccount()->first()] as $account) {
        if ($account) {
            $account->forceFill(['is_active' => false, 'password' => Str::random(56), 'remember_token' => null])->saveQuietly();
            DB::table('sessions')->where('user_id', $account->id)->delete();
        }
    }
    if ($employer) {
        $employer->forceFill(['archived_at' => now()])->saveQuietly();
    }
    $disk = Storage::disk(EmployerEngagementDocuments::DISK);
    foreach ($disk->files('', true) as $file) {
        $disk->delete($file);
    }
    foreach (array_reverse($disk->directories('', true)) as $directory) {
        $disk->deleteDirectory($directory);
    }
    rmdir($privateFiles);
    fwrite(STDERR, "Temporary accounts disabled and synthetic employer archived.\n");
}

exit($failed ? 1 : 0);