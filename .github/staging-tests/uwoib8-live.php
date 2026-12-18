<?php
use App\Http\Controllers\Admin\AgentModuleController;
use App\Models\{AgentAgreement, User};
use App\Services\{AffiliateAgreementTemplates, AgentAgreementService};
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Mail, Notification, Queue, Schema, Storage};
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-production') exit(1);
$metadata = json_decode(file_get_contents('.deployment-source.json'), true);
if (($metadata['commit'] ?? null) !== getenv('QA_COMMIT')) exit(2);
$files = ['app/Http/Controllers/Admin/AgentModuleController.php', 'app/Services/AgentAgreementService.php',
    'app/Services/AffiliateAgreementTemplates.php', 'resources/views/agreements/affiliate-agreement.blade.php',
    'resources/views/agreements/affiliate/affiliate-ph.blade.php','resources/views/agreements/affiliate/affiliate-india.blade.php',
    'resources/views/agreements/affiliate/interim-ph.blade.php','resources/views/agreements/affiliate/interim-india.blade.php'];
if (!hash_equals((string) getenv('QA_HASH'), hash('sha256', implode('', array_map('file_get_contents', $files))))) exit(3);

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$origin = 'https://luvep.com';
if (rtrim(config('app.url'), '/') !== $origin || DB::getDatabaseName() !== 'epathways_production'
    || !Schema::hasColumn('agent_agreements', 'template_key')) exit(4);
$engines = DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', DB::getDatabaseName())
    ->where('TABLE_TYPE', 'BASE TABLE')->distinct()->pluck('ENGINE');
if ($engines->isEmpty() || $engines->contains(fn ($engine) => strtoupper((string) $engine) !== 'INNODB')) exit(5);

function check(bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
}
function stagingRequest(string $path, string $method, array $data = []): Request {
    global $app, $origin;
    $request = Request::create($origin.$path, $method, $data, [], [], ['HTTP_X_INERTIA' => 'true']);
    $app->instance('request', $request);
    $store = app('session')->driver('array');
    $store->start();
    $request->setLaravelSession($store);
    $app->instance('session.store', $store);
    $app->make('redirect')->setSession($store);
    return $request;
}

Mail::fake();
Queue::fake();
Notification::fake();
$prefix = 'agreement-qa-'.Str::lower(Str::random(12));
$filesystems = new Filesystem;
$tempRoot = sys_get_temp_dir().'/'.$prefix;
$filesystems->ensureDirectoryExists($tempRoot, 0700);
Storage::set('local', Storage::build(['driver' => 'local', 'root' => $tempRoot, 'throw' => true]));
$staff = $partner = null;
$results = [];
$step = 'initialization';
$done = false;
DB::beginTransaction();
try {
    $staff = User::withoutEvents(fn () => User::create(['name'=>'Synthetic Agreement Reviewer','email'=>$prefix.'-staff@example.test',
        'password'=>Str::random(64),'role'=>'super_admin','is_active'=>true]));
    $partner = User::withoutEvents(fn () => User::create(['name'=>'Synthetic Affiliate Partner','email'=>$prefix.'-partner@example.test',
        'password'=>Str::random(64),'role'=>'agent','is_active'=>true]));
    Auth::setUser($staff);

    $expected = ['affiliate-ph'=>'Affiliate Partner Agreement PH','affiliate-india'=>'Affiliate Partner Agreement India',
        'interim-ph'=>'Interim Affiliate Agreement PH','interim-india'=>'Interim Affiliate Agreement India'];
    check(AffiliateAgreementTemplates::OPTIONS === $expected, 'Options differ from the four approved labels.');
    $controller = app(AgentModuleController::class);
    $service = app(AgentAgreementService::class);
    $agentPath = '/admin/agents/'.$partner->id;
    $show = stagingRequest($agentPath, 'GET');
    $page = $controller->show($show, $partner, $service)->toResponse($show)->getData(true);
    check(array_keys($page['props']['agreementTemplates']) === array_keys($expected), 'The admin profile did not expose all template choices.');

    foreach ($expected as $key => $label) {
        $step = $key;
        $feeKey = str_ends_with($key, '-india') ? 'student_partner_share' : 'nz_1_5_amount';
        $feeValue = str_ends_with($key, '-india') ? 'NZD 1,712.34' : 'PhP 11,234.56';
        $payload = ['template_key'=>$key,'agent_full_name'=>'Synthetic Affiliate Partner','agent_passport'=>'QA-TEST-ONLY',
            'effective_date'=>'20 January 2027',$feeKey=>$feeValue];
        $preview = $controller->previewAgreement(stagingRequest($agentPath.'/agreement/preview','POST',$payload), $partner, $service);
        check($preview->isSuccessful() && str_contains($preview->getContent(), $label)
            && str_contains($preview->getContent(), $feeValue), 'Preview lost the expected title or field value.');

        $draftResponse = $controller->generateAgreement(stagingRequest($agentPath.'/agreement/generate','POST',$payload + ['intent'=>'draft']),
            $partner, $service);
        $draft = AgentAgreement::where('agent_id', $partner->id)->latest('version')->firstOrFail();
        check($draftResponse->isRedirect() && $draft->is_draft && $draft->template_key === $key && $draft->fields[$feeKey] === $feeValue,
            'The saved draft lost template metadata or the editable field.');

        $issued = $controller->generateAgreement(stagingRequest($agentPath.'/agreement/generate','POST',$payload + ['draft_id'=>$draft->id]),
            $partner, $service);
        $draft->refresh();
        check($issued->isRedirect() && !$draft->is_draft && !$draft->sent_at && !$draft->company_signed_at && !$draft->agent_signed_at
            && $draft->issued_file_path === $draft->file_path, 'Issuing the draft changed signing or mail state.');
        $download = $controller->downloadAgreement(stagingRequest($agentPath.'/agreement/download?agreement='.$draft->id,'GET'), $partner);
        ob_start();
        $download->sendContent();
        $pdf = ob_get_clean();
        check($download->isSuccessful() && str_starts_with($pdf, '%PDF') && strlen($pdf) > 1000, 'Generated PDF could not be downloaded.');
        $pages = preg_match_all('~/Type\s*/Page\b~', $pdf);
        check($pages > 0 && (!str_starts_with($key, 'interim-') || $pages === 1), 'Unexpected agreement PDF page count.');
        $results[$key] = ['pages'=>$pages,'preview'=>true,'draft'=>true,'pdf'=>true];
    }

    check(AgentAgreement::where('agent_id', $partner->id)->count() === 4, 'Expected four distinct issued versions.');
    check(!Mail::hasSent(App\Mail\AffiliateAgreementInvitation::class) && !Mail::hasQueued(App\Mail\AffiliateAgreementInvitation::class)
        && Queue::pushedJobs() === [], 'Verification unexpectedly requested a signing email or queued job.');
    $done = true;
} catch (Throwable $error) {
    fwrite(STDERR, 'Live agreement verification failed at '.$step.': '.$error::class.
        ($error::class === RuntimeException::class ? ' '.$error->getMessage() : ' line '.$error->getLine())."\n");
} finally {
    DB::rollBack();
    $filesystems->deleteDirectory($tempRoot);
}
if (!$done) exit(1);
echo json_encode(['verified_revision'=>$metadata['commit'],'templates'=>$results,'partner_emails_sent'=>0,
    'synthetic_records_rolled_back'=>true,'temporary_pdf_files_removed'=>!is_dir($tempRoot)], JSON_THROW_ON_ERROR)."\n";
