<?php

use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use App\Models\VisaType;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

$target = getenv('QA_TARGET');
if (! in_array($target, ['staging', 'production', 'local'], true)
    || ($target !== 'local' && realpath(getcwd()) !== '/var/www/epathways-'.$target)) {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = match ($target) {
    'production' => 'https://luvep.com',
    'staging' => 'https://staging.epathways.co.nz',
    default => 'http://localhost',
};
$revision = getenv('QA_HASH');
if ($target !== 'local' && (
    rtrim(config('app.url'), '/') !== $origin
    || ! hash_equals((string) $revision, hash_file('sha256', 'app/Http/Controllers/LeadPortalController.php'))
    || DB::connection()->getDriverName() !== 'mysql'
    || (DB::connection()->getDatabaseName() === 'epathways_staging') !== ($target === 'staging')
)) {
    fwrite(STDERR, "Unexpected app, database, or deployed revision.\n");
    exit(1);
}

function verify(bool $condition, string $checkpoint): void
{
    if (! $condition) {
        throw new RuntimeException($checkpoint);
    }
}

if ($target === 'local') {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
} else {
    $engines = DB::table('information_schema.TABLES')
        ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())->where('TABLE_TYPE', 'BASE TABLE')
        ->distinct()->pluck('ENGINE');
    verify($engines->isNotEmpty() && $engines->every(fn ($engine) => strtoupper((string) $engine) === 'INNODB'), 'Database engine does not guarantee rollback.');
}
verify(Schema::hasColumn('leads', 'family_assessment_user_id'), 'Family assessment migration is missing.');

$fakeFiles = sys_get_temp_dir().'/wdd8rr-'.Str::uuid();
config([
    'session.driver' => 'file',
    'session.files' => $fakeFiles.'/sessions',
    'cache.default' => 'array',
    'logging.default' => 'stderr',
]);
Mail::fake();
Notification::fake();
Queue::fake();
(new Filesystem)->ensureDirectoryExists($fakeFiles.'/sessions', 0700);
Storage::set('local', Storage::build(['driver' => 'local', 'root' => $fakeFiles.'/documents', 'throw' => true]));
$kernel = $app->make(HttpKernel::class);

function requestAs(array &$browser, string $method, string $path, array $values = [])
{
    global $kernel, $origin;
    Auth::forgetGuards();
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    $values += $method === 'POST' ? ['_token' => $browser['token'] ?? null] : [];
    $request = Request::create($origin.$path, $method, $values, $browser['cookies'] ?? [], [], [
        'HTTP_ACCEPT' => $method === 'POST' ? 'application/json' : 'text/html',
        'HTTP_REFERER' => $origin.'/portal/lead/forms',
    ]);
    $response = $kernel->handle($request);
    foreach ($response->headers->getCookies() as $cookie) {
        $browser['cookies'][$cookie->getName()] = $cookie->getValue();
    }
    if ($request->hasSession()) {
        $browser['token'] = $request->session()->token();
    }
    return $response;
}

function signIn(User $account, string $password): array
{
    $browser = [];
    verify(requestAs($browser, 'GET', '/login')->isSuccessful(), 'Sign-in page failed.');
    $response = requestAs($browser, 'POST', '/login', ['email' => $account->email, 'password' => $password]);
    verify($response->isRedirect() && Auth::id() === $account->id, 'Synthetic account could not sign in ('.$response->getStatusCode().').');
    return $browser;
}

function pageProps($response): array
{
    verify($response->isSuccessful(), 'Portal page returned '.$response->getStatusCode().'.');
    $html = new DOMDocument;
    @$html->loadHTML($response->getContent());
    $payload = $html->getElementById('app')?->getAttribute('data-page');
    verify((bool) $payload, 'Portal page has no Inertia data.');
    return json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['props'];
}

function syntheticUser(string $email, string $role, string $password, ?int $leadId = null): User
{
    return User::withoutEvents(fn () => User::create([
        'name' => 'Family VIF runtime check', 'email' => $email, 'password' => $password,
        'role' => $role, 'is_active' => true, 'lead_id' => $leadId,
    ]));
}

$phase = 'initialization';
$run = Str::lower(Str::random(10));
$prefix = 'runtime-wdd8rr-'.$run;
$visaCode = strtoupper($prefix);
$passed = false;
DB::beginTransaction();
try {
    $visa = VisaType::withoutEvents(fn () => VisaType::create([
        'code' => $visaCode, 'name' => 'Visitor Visa Runtime QA '.$run, 'category' => 'Visitor', 'active' => false,
    ]));
    $password = Str::random(48);
    $staff = syntheticUser($prefix.'-admin@example.test', User::ROLE_ADMIN, $password);
    $phase = 'staff authentication';
    $staffSession = signIn($staff, $password);

    foreach ([2, 3] as $size) {
        $phase = "creating {$size} synthetic applicants";
        $familyEmail = $prefix.'-'.$size.'@example.test';
        $members = [];
        foreach (array_slice(['Aster', 'Birch', 'Cedar', 'Extra'], 0, $size + 1) as $index => $name) {
            $members[] = Lead::withoutEvents(fn () => Lead::create([
                'lead_id' => 'QA-'.Str::upper(Str::random(14)),
                'first_name' => $name, 'last_name' => 'Runtime QA', 'email' => $familyEmail,
                'source' => 'manual', 'inz_visa_type' => $visa->name, 'is_immigration_case' => true,
                'portal_invitation_status' => $index === 0 ? 'accepted' : 'pending',
            ]));
        }
        $excluded = array_pop($members);
        $primary = $members[0];
        $client = syntheticUser($familyEmail, User::ROLE_LEAD, $password, $primary->id);
        $extraIds = array_map(fn ($lead) => $lead->id, array_slice($members, 1));

        $phase = "authorizing {$size} family cases";
        $grant = requestAs($staffSession, 'POST', "/admin/leads/{$primary->id}/portal-invitation/family-cases", ['family_case_ids' => $extraIds]);
        verify($grant->isRedirect(), 'Family grant returned '.$grant->getStatusCode().'.');
        $clientSession = signIn($client, $password);
        $forms = pageProps(requestAs($clientSession, 'GET', '/portal/lead/forms'));
        $cards = array_filter($forms['cards'], fn ($card) => str_starts_with($card['key'], 'visa-'));
        verify(count($cards) === $size, 'Wrong number of family assessments in Forms.');
        $denied = requestAs($clientSession, 'GET', '/portal/lead/visa-assessment?case='.$excluded->id);
        verify($denied->getStatusCode() === 404, 'Unapproved applicant was accessible.');

        $countries = ['Japan', 'Canada', 'France'];
        $assessmentIds = [];
        foreach ($members as $index => $member) {
            $phase = "submitting applicant ".($index + 1)." of {$size}";
            $start = requestAs($clientSession, 'POST', '/portal/lead/visa-assessment/family-start?case='.$member->id);
            verify($start->isRedirect(), 'Start returned '.$start->getStatusCode().'.');
            $url = '/portal/lead/visa-assessment?case='.$member->id;
            $form = pageProps(requestAs($clientSession, 'GET', $url));
            verify($form['assessment_applicant'] === $member->first_name.' Runtime QA', 'The form belongs to another applicant.');
            $saved = requestAs($clientSession, 'POST', $url, [
                'field_values' => ['current_country' => $countries[$index]], 'submit_assessment' => true,
            ]);
            verify($saved->isRedirect(), 'Submit returned '.$saved->getStatusCode().'.');
            $linked = $member->fresh()->assessment;
            $assessmentIds[] = $linked?->id;
            verify($linked?->intakeable?->current_country === $countries[$index], 'Answer was linked to the wrong case.');
            $document = LeadDocument::where('lead_id', $member->id)->where('source_variant', 'vif')->sole();
            verify($document->original_name === $member->first_name.' Runtime QA VIF.pdf', 'Generated VIF filename does not match the case.');
            verify(str_starts_with(Storage::disk('local')->get($document->file_path), '%PDF'), 'Generated file was not a PDF.');
        }
        verify(count(array_unique($assessmentIds)) === $size, 'Family applicants share an assessment record.');

        foreach ($members as $index => $member) {
            $phase = "verifying staff Documents for applicant ".($index + 1)." of {$size}";
            $case = pageProps(requestAs($staffSession, 'GET', "/portal/immigration/cases/{$member->id}/profile?tab=documents"));
            $vif = $case['vif'];
            verify($vif['id'] === $member->fresh()->assessment->intakeable_id, 'Staff preview points to a different assessment.');
            $documents = array_values(array_filter($case['documents'], fn ($doc) => $doc['source_variant'] === 'vif'));
            verify(count($documents) === 1 && $documents[0]['original_name'] === $member->first_name.' Runtime QA VIF.pdf', 'Staff Documents contains an incorrect VIF.');
            $preview = requestAs($staffSession, 'GET', $vif['preview_url']);
            verify($preview->isSuccessful() && str_contains($preview->getContent(), $countries[$index]), 'Staff preview does not show the applicant answer.');
        }
        echo "PASS: {$size} applicants used one login. Every VIF and unique answer matched its staff case; unapproved case denied.\n";
    }
    $passed = true;
} catch (Throwable $e) {
    $reason = get_class($e) === RuntimeException::class ? $e->getMessage() : get_class($e).' at line '.$e->getLine();
    fwrite(STDERR, "Verification failed at {$phase}: {$reason}\n");
} finally {
    DB::rollBack(0);
    (new Filesystem)->deleteDirectory($fakeFiles);
}
verify(! User::where('email', 'like', $prefix.'%@example.test')->exists() && ! VisaType::where('code', $visaCode)->exists(),
    'Synthetic test data remained after rollback.');
echo "Synthetic data rolled back. Files were written only to temporary storage.\n";
exit($passed ? 0 : 1);
