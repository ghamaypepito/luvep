<?php
use App\Http\Controllers\LeadPortalInvitationController;
use App\Models\{ActivityLog, Lead, User, VisaType};
use App\Services\CommunicationService;
use App\Services\Immigration\FamilyAssessmentAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Mail, Notification, Queue};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

if (realpath(getcwd()) !== '/var/www/epathways-production') exit(1);
$source = json_decode(file_get_contents('.deployment-source.json'), true);
if (($source['commit'] ?? null) !== 'b1ae5c7f317c33bbb3b26a282cfa49b54b35b22f') exit(2);
$files = ['app/Http/Controllers/LeadPortalInvitationController.php', 'app/Services/Immigration/FamilyAssessmentAccess.php', 'app/Models/Lead.php'];
if (!hash_equals((string) getenv('QA_HASH'), hash('sha256', implode('', array_map('file_get_contents', $files))))) exit(3);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$origin = 'https://luvep.com';
if (rtrim(config('app.url'), '/') !== $origin || DB::getDatabaseName() !== 'epathways_production') exit(4);
$engines = DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', DB::getDatabaseName())
    ->where('TABLE_TYPE', 'BASE TABLE')->distinct()->pluck('ENGINE');
if ($engines->isEmpty() || $engines->contains(fn ($engine) => strtoupper((string) $engine) !== 'INNODB')) exit(5);
if (config('session.driver') === 'database' && DB::connection(config('session.connection')) !== DB::connection()) exit(6);
if (config('auth.passwords.'.config('auth.defaults.passwords').'.connection')
    && DB::connection(config('auth.passwords.'.config('auth.defaults.passwords').'.connection')) !== DB::connection()) exit(7);

function verify(bool $condition, string $checkpoint): void {
    if (! $condition) throw new RuntimeException($checkpoint);
}
function syntheticCase(string $label, string $email, string $status, VisaType $visa): Lead {
    return Lead::withoutEvents(fn () => Lead::create([
        'lead_id' => 'QA-2QBGDU-'.Str::upper(Str::random(12)),
        'first_name' => $label, 'last_name' => 'Production QA', 'email' => $email,
        'source' => 'manual', 'is_immigration_case' => true, 'inz_visa_type' => $visa->name,
        'portal_invitation_status' => $status,
    ]));
}
function syntheticUser(string $email, string $role, ?Lead $case = null): User {
    return User::withoutEvents(fn () => User::create([
        'name' => 'Family Reconciliation QA', 'email' => $email, 'password' => Str::random(64),
        'role' => $role, 'lead_id' => $case?->id, 'is_active' => true, 'remember_token' => Str::random(40),
    ]));
}
function syntheticRequest(string $action, array $data): Request {
    global $app;
    $request = Request::create('https://luvep.com/admin/portal-invitations/'.$action, 'POST', $data);
    $app->instance('request', $request);
    $store = app('session')->driver('array');
    $store->start();
    $request->setLaravelSession($store);
    $app->instance('session.store', $store);
    app('redirect')->setSession($store);
    return $request;
}
function review(LeadPortalInvitationController $controller, FamilyAssessmentAccess $access, Lead $case): array {
    return json_decode($controller->reviewFamilyCases($case->id, $access)->getContent(), true, flags: JSON_THROW_ON_ERROR);
}

Mail::fake();
Queue::fake();
Notification::fake();
$interceptor = new class extends CommunicationService {
    public int $count = 0;
    public function __construct() {}
    public function sendTemplated(string $key, Lead $lead, array $extraContext = [], ?string $department = null, ?string $extraCc = null, array $attachments = []): array {
        verify($key === 'send_portal_credentials' && str_starts_with($lead->lead_id, 'QA-2QBGDU-')
            && str_ends_with($lead->email, '@example.test'), 'Unexpected outbound request.');
        $this->count++;
        return ['email' => null, 'sms' => null];
    }
};
$app->instance(CommunicationService::class, $interceptor);
$prefix = 'live-family-'.Str::lower(Str::random(14));
$phase = 'initialization';
$success = false;
DB::beginTransaction();
try {
    $visa = VisaType::whereRaw('LOWER(category) = ?', ['visitor'])->where('name', 'like', 'General Visitor Visa%')->firstOrFail();
    $staff = syntheticUser("{$prefix}-staff@example.test", User::ROLE_ADMIN);
    Auth::setUser($staff);
    $controller = app(LeadPortalInvitationController::class);
    $access = app(FamilyAssessmentAccess::class);

    $phase = 'live changed-email discovery';
    $house = "{$prefix}-house@example.test";
    $other = "{$prefix}-old@example.test";
    $primary = syntheticCase('Primary', $house, 'accepted', $visa);
    $login = syntheticUser($house, User::ROLE_LEAD, $primary);
    $member = syntheticCase('Previously revoked', $other, 'revoked', $visa);
    syntheticUser($other, User::ROLE_REVOKED_LEAD, $member);
    verify(review($controller, $access, $primary)['candidates'] === [], 'Unmatched case appeared before the email change.');
    $member->update(['email' => $house]);
    $excluded = syntheticCase('Unapproved', $house, 'pending', $visa);
    $suggestions = array_column(review($controller, $access, $primary)['candidates'], 'id');
    verify(in_array($member->id, $suggestions, true) && in_array($excluded->id, $suggestions, true)
        && $access->sharedCases($login, $primary)->isEmpty(), 'A matching case was missing or received access before approval.');
    $controller->grantFamilyCases(syntheticRequest('family-cases', [
        'reviewed_email' => $house, 'family_case_ids' => [$member->id],
    ]), $primary->id, $access);
    verify($access->sharedCases($login, $primary)->modelKeys() === [$member->id], 'Selected and unapproved cases were not kept separate.');

    $phase = 'revoked email recovery and account ownership';
    $recover = "{$prefix}-recover@example.test";
    $former = syntheticCase('Former login', $recover, 'accepted', $visa);
    $oldLogin = syntheticUser($recover, User::ROLE_LEAD, $former);
    $target = syntheticCase('New login', $recover, 'pending', $visa);
    $partner = syntheticCase('Approved partner', $recover, 'pending', $visa);
    verify(review($controller, $access, $target)['blocked'], 'An active email owner did not block reassignment.');
    $controller->revoke(syntheticRequest('revoke', []), $former->id);
    verify(review($controller, $access, $target)['blocked'], 'The former case still uses the address.');
    $former->refresh()->update(['email' => "{$prefix}-moved@example.test"]);
    $preview = review($controller, $access, $target);
    verify(!$preview['blocked'] && $preview['recovery']['case_id'] === $former->id, 'Eligible revoked ownership was not offered for recovery.');
    try {
        $controller->generateCredentials(syntheticRequest('generate-credentials', [
            'reviewed_email' => $recover, 'family_case_ids' => [$partner->id],
        ]), $target->id, $access);
        throw new RuntimeException('Recovery proceeded without explicit confirmation.');
    } catch (ValidationException $expected) {
        verify($oldLogin->fresh()->email === $recover, 'Unconfirmed recovery altered the old login.');
    }
    $request = syntheticRequest('generate-credentials', [
        'reviewed_email' => $recover, 'family_case_ids' => [$partner->id], 'release_revoked_case_id' => $former->id,
    ]);
    $controller->generateCredentials($request, $target->id, $access);
    $newLogin = $target->portalUser()->sole();
    $oldLogin->refresh();
    verify($request->session()->get('generated_credentials.email') === $recover
        && $newLogin->email === $recover && $access->sharedCases($newLogin, $target->fresh())->modelKeys() === [$partner->id],
        'Recovery did not grant only the selected family case.');
    verify(!$oldLogin->is_active && $oldLogin->role === User::ROLE_REVOKED_LEAD && $oldLogin->remember_token === null
        && (int) $oldLogin->lead_id === $former->id, 'Old login was reactivated or its case ownership changed.');
    verify(ActivityLog::where('action','portal_invitation.revoked_email_released')->where('user_id',$staff->id)
        ->where('properties->new_case_id',$target->id)->exists() && $interceptor->count === 1, 'Missing scoped audit or mail interception.');

    $phase = 'previously linked case changes email';
    $member->refresh()->update(['email' => $recover]);
    verify(!$member->fresh()->family_assessment_user_id && $access->sharedCases($login, $primary)->isEmpty(),
        'Previous login retained access after the change.');
    verify(in_array($member->id, array_column(review($controller, $access, $target->fresh())['candidates'],'id'), true),
        'Previously linked case was not offered to the new family.');
    $controller->grantFamilyCases(syntheticRequest('family-cases', [
        'reviewed_email' => $recover, 'family_case_ids' => [$member->id],
    ]), $target->id, $access);
    $approved = $access->sharedCases($newLogin, $target->fresh())->modelKeys();
    sort($approved);
    $expected = [$member->id, $partner->id];
    sort($expected);
    verify($approved === $expected && !$excluded->fresh()->family_assessment_user_id, 'Wrong assessments on the approved login.');
    $success = true;
} catch (Throwable $e) {
    fwrite(STDERR, 'Verification failed at '.$phase.' ('.$e::class.'): '.($e::class === RuntimeException::class ? $e->getMessage() : 'line '.$e->getLine())."\n");
} finally {
    DB::rollBack();
}
if (!$success) exit(1);
echo json_encode([
    'verified_revision'=>$source['commit'], 'current_email_refreshed'=>true, 'explicit_admin_approval'=>true,
    'active_owner_protected'=>true, 'revoked_recovery_audited'=>true, 'old_login_disabled'=>true,
    'former_family_link_removed_after_email_change'=>true, 'approved_assessments_in_recovered_login'=>3,
    'external_mail_sent'=>0, 'synthetic_rows_rolled_back'=>true,
], JSON_THROW_ON_ERROR)."\n";
