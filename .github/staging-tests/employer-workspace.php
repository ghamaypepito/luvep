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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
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
if (rtrim((string) config('app.url'), '/') !== $origin) {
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
    $request = Request::create($path, 'POST');
    $request->setLaravelSession(app('session')->driver('array'));
    $request->session()->start();
    $request->setUserResolver(fn () => $actor);
    Auth::setUser($actor);
    app()->instance('request', $request);

    return $request;
}

$id = strtolower(Str::random(10));
$employerEmail = "xyrken+employer-qa-{$id}@gmail.com";
$staff = null;
$employer = null;
$failed = false;
$step = 'read the staging mail configuration';
$mailDriver = config('mail.mailers.'.config('mail.default').'.transport');
$outbound = in_array($mailDriver, ['smtp', 'sendmail', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun'], true);
echo $outbound ? "Staging has an outbound mail transport.\n" : "Staging outbound delivery is unavailable or unverified. Using a process-local mail capture.\n";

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
    echo "Temporary staff login passed.\n";

    $owners = '/portal/immigration/employers';
    $checks = '/portal/immigration/employer-job-checks';
    $staffHeaders = ['X-CSRF-TOKEN' => $staffToken, 'Referer' => $origin.$owners];
    $step = 'create the synthetic employer and request portal access';
    $company = 'STAGING QA ONLY - Employer '.$id;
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
    if ($outbound) {
        check(send($origin, $staffCookies, 'POST', $generate, [], $staffHeaders)->redirect(), 'generate the employer credentials');
        $page = send($origin, $staffCookies, 'GET', $invitations);
        check($page->successful() && preg_match('/ data-page="([^"]+)"/', $page->body(), $matches) === 1, 'open the one-time credentials response');
        $props = json_decode(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true, flags: JSON_THROW_ON_ERROR)['props'] ?? [];
        $credential = $props['credentials'] ?? [];
        check(($credential['email'] ?? null) === $employerEmail && ! empty($credential['password']), 'verify the generated credentials');
        $employerPassword = $credential['password'];
        check(str_contains((string) ($props['flash']['success'] ?? ''), 'sent to the mail service'), 'verify outbound credentials acceptance');
        unset($credential, $matches, $props, $page);
    } else {
        config(['mail.default' => 'array']);
        $transport = Mail::mailer('array')->getSymfonyTransport();
        app(EmployerPortalController::class)->generate(sessionRequest($generate, $staff), $employer->id);
        $message = $transport->messages()->sole()->getOriginalMessage();
        check($message->getTo()[0]->getAddress() === $employerEmail, 'verify the captured credentials recipient');
        check(preg_match('/^Password: ([A-Za-z0-9]+)\r?$/m', $message->getTextBody(), $matches) === 1, 'verify the captured credential message');
        $employerPassword = $matches[1];
        unset($matches, $message);
    }
    echo "Employer credentials and message handoff passed.\n";

    $step = 'create the Job Check, set fees and issue the engagement and invoice';
    check(send($origin, $staffCookies, 'POST', $checks, ['employer_id' => $employer->id, 'role_title' => 'STAGING QA Butcher', 'assigned_to' => $staff->id], $staffHeaders)->redirect(), 'create the Job Check');
    $job = $employer->jobChecks()->sole();
    $base = $checks.'/'.$job->id;
    check(send($origin, $staffCookies, 'PATCH', $base.'/engagement-pricing', [
        'professional_fee' => '800.00', 'inz_fee' => '735.00', 'advertising_fee' => '180.00', 'include_gst' => '1',
    ], $staffHeaders)->redirect(), 'save the fee draft');
    check($job->fresh()->engagementTotals() === ['subtotal_cents' => 171500, 'gst_cents' => 12000, 'total_cents' => 183500], 'verify GST and total');
    check(send($origin, $staffCookies, 'POST', $base.'/engagement', [
        'adviser_id' => $staff->id, 'issued_date' => now('Pacific/Auckland')->toDateString(),
        'due_date' => now('Pacific/Auckland')->addWeek()->toDateString(),
    ], $staffHeaders)->redirect(), 'issue the Employer documents');
    $pack = $job->engagements()->sole();
    check($pack->agreement_document_id && $pack->invoice_document_id, 'verify both issued PDFs');
    echo "Invoice issued. Subtotal NZD 1715.00, GST NZD 120.00, total NZD 1835.00.\n";

    $step = 'verify the document email and its invoice and agreement attachments';
    $emailPath = $base.'/engagement/email';
    if ($outbound) {
        check(send($origin, $staffCookies, 'POST', $emailPath, [], $staffHeaders)->redirect(), 'send the linked documents');
        check(App\Models\ActivityLog::where('action', 'immigration_employer.engagement_email_sent')
            ->where('properties->engagement_id', $pack->id)->exists(), 'verify outbound attachment acceptance');
    } else {
        $transport->flush();
        app(ImmigrationEmployerController::class)->emailEngagement(sessionRequest($emailPath, $staff), $job->id, app(EmployerEngagementDocuments::class));
        $message = $transport->messages()->sole()->getOriginalMessage();
        check($message->getTo()[0]->getAddress() === $employerEmail, 'verify the captured documents recipient');
        $attachments = $message->getAttachments();
        check(count($attachments) === 2 && str_starts_with($attachments[0]->getBody(), '%PDF-') && str_starts_with($attachments[1]->getBody(), '%PDF-'), 'verify both captured PDF attachments');
    }
    echo "Agreement and invoice email handoff passed.\n";

    $step = 'sign in as the test employer, open the PDFs, sign and download the signed copy';
    $clientCookies = new CookieJar;
    $clientHome = '/portal/employer/dashboard';
    $clientToken = login($origin, $clientCookies, $employerEmail, $employerPassword, $clientHome);
    unset($employerPassword);
    $packPath = '/portal/employer/engagements/'.$pack->id;
    foreach (['agreement', 'invoice'] as $kind) {
        $pdf = send($origin, $clientCookies, 'GET', $packPath.'/'.$kind);
        check($pdf->successful() && str_starts_with($pdf->body(), '%PDF-'), 'download the issued '.$kind);
    }
    $image = imagecreatetruecolor(240, 70);
    imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
    imagestring($image, 5, 10, 30, 'STAGING QA ONLY', imagecolorallocate($image, 0, 0, 0));
    ob_start();
    imagepng($image);
    $signature = 'data:image/png;base64,'.base64_encode(ob_get_clean());
    check(send($origin, $clientCookies, 'POST', $packPath.'/sign', [
        'signer_name' => 'STAGING QA ONLY', 'signer_title' => 'Synthetic Test Director',
        'signature_data' => $signature, 'terms_accepted' => '1',
    ], ['X-CSRF-TOKEN' => $clientToken, 'Referer' => $origin.$clientHome])->redirect(), 'submit the synthetic signature');
    check($pack->fresh()->signed_at !== null, 'verify the persisted signature');
    $signed = send($origin, $clientCookies, 'GET', $packPath.'/signed');
    check($signed->successful() && str_starts_with($signed->body(), '%PDF-'), 'download the signed PDF');
    echo "Employer login, invoice and agreement downloads, and signed PDF passed.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, "Staging Employer smoke check stopped at: {$step} (".get_class($exception).").\n");
    $failed = true;
} finally {
    foreach ([$staff, $employer?->portalAccount()->first()] as $account) {
        if ($account) {
            $account->forceFill(['is_active' => false, 'password' => Str::random(56), 'remember_token' => null])->save();
        }
    }
    echo "Temporary accounts were disabled.\n";
}

exit($failed ? 1 : 0);
