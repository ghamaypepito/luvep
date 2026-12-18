<?php
use App\Models\{ActivityLog, Lead, User, VisaType};
use App\Services\CommunicationService;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Mail, Notification, Queue};
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$run = (string) getenv('QA_RUN');
$prefix = "QA-2QBGDU-{$run}";
$origin = 'https://staging.epathways.co.nz';
$revisionFiles = ['app/Http/Controllers/LeadPortalInvitationController.php', 'app/Services/Immigration/FamilyAssessmentAccess.php', 'app/Models/Lead.php'];
$revision = hash('sha256', implode('', array_map('file_get_contents', $revisionFiles)));
if (!preg_match('/^\d+-\d+$/D', $run) || rtrim(config('app.url'), '/') !== $origin
    || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || (getenv('QA_MODE') !== 'cleanup' && !hash_equals((string) getenv('QA_HASH'), $revision))) exit(2);

function verify(bool $condition, string $name): void {
    if (! $condition) throw new RuntimeException($name);
}
function caseRecord(string $suffix): Lead {
    return Lead::where('lead_id', $GLOBALS['prefix'].'-'.$suffix)->sole();
}
function caseEmail(string $suffix): string {
    return Str::lower($GLOBALS['prefix']).'-'.$suffix.'@example.test';
}
function passwordFor(string $suffix): string {
    return hash_hmac('sha256', $GLOBALS['prefix'].'-'.$suffix, config('app.key'));
}
function fakeUser(string $suffix, string $role, ?Lead $case = null, ?string $email = null): User {
    return User::withoutEvents(fn () => User::create([
        'name' => 'Staging Family QA', 'email' => $email ?? caseEmail($suffix), 'role' => $role,
        'password' => passwordFor($suffix), 'lead_id' => $case?->id, 'is_active' => true,
    ]));
}
function requestAs(array &$browser, string $method, string $path, array $values = []): array {
    global $app, $origin;
    Auth::forgetGuards();
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    if ($method === 'POST') $values += ['_token' => $browser['token'] ?? null];
    $request = Request::create($origin.$path, $method, $values, $browser['cookies'] ?? [], [], [
        'HTTP_ACCEPT' => 'text/html', 'HTTP_REFERER' => $origin.'/admin/portal-invitations',
    ]);
    $response = $app->make(Kernel::class)->handle($request);
    foreach ($response->headers->getCookies() as $cookie) {
        $browser['cookies'][$cookie->getName()] = $cookie->getValue();
    }
    if ($request->hasSession()) $browser['token'] = $request->session()->token();
    return [$response, $request];
}
function accountPayload(string $suffix): array {
    return ['email' => caseEmail($suffix), 'password' => passwordFor($suffix)];
}

$mode = getenv('QA_MODE');
try {
    switch ($mode) {
        case 'setup':
            $result = DB::transaction(function () use ($prefix) {
                $visa = VisaType::whereRaw('LOWER(category) = ?', ['visitor'])->where('name', 'like', 'General Visitor Visa%')->first()
                    ?? VisaType::create(['code' => $prefix, 'name' => 'General Visitor Visa (Family QA)', 'category' => 'Visitor', 'active' => false]);
                fakeUser('admin', User::ROLE_ADMIN);
                $cases = [];
                foreach ([
                    'primary' => ['Aster', 'household', 'accepted'],
                    'returning' => ['Birch', 'archived', 'revoked'],
                    'excluded' => ['Cedar', 'unmatched', 'pending'],
                    'former' => ['Dahlia', 'previous', 'revoked'],
                    'target' => ['Elm', 'recover', 'pending'],
                    'partner' => ['Hazel', 'recover', 'pending'],
                    'protected' => ['Iris', 'protected', 'pending'],
                ] as $suffix => [$first, $address, $status]) {
                    $case = Lead::withoutEvents(fn () => Lead::create([
                        'lead_id' => "{$prefix}-{$suffix}", 'first_name' => $first, 'last_name' => 'Family QA',
                        'email' => caseEmail($address), 'source' => 'manual', 'is_immigration_case' => true,
                        'inz_visa_type' => $visa->name, 'portal_invitation_status' => $status,
                        'portal_invitation_requested_at' => now(),
                     ]));
                    $cases[$suffix] = ['id' => $case->id, 'name' => "{$first} Family QA"];
                }
                fakeUser('household', User::ROLE_LEAD, caseRecord('primary'));
                fakeUser('archived', User::ROLE_REVOKED_LEAD, caseRecord('returning'));
                fakeUser('former', User::ROLE_REVOKED_LEAD, caseRecord('former'), caseEmail('recover'));
                fakeUser('protected', User::ROLE_LEAD);
                return ['staff' => accountPayload('admin'), 'household' => accountPayload('household'), 'cases' => $cases, 'tag' => $prefix];
            });
            break;
        case 'change':
            caseRecord('returning')->update(['email' => caseEmail('household')]);
            caseRecord('excluded')->update(['email' => caseEmail('household')]);
            $result = ['changed' => true];
            break;
        case 'move-linked':
            $returning = caseRecord('returning');
            verify($returning->family_assessment_user_id !== null, 'Shared case setup is incomplete.');
            $returning->update(['email' => caseEmail('recover')]);
            verify($returning->fresh()->family_assessment_user_id === null, 'Previous family access persisted after changing the email.');
            $result = ['changed' => true];
            break;
        case 'recover':
            Mail::fake();
            Notification::fake();
            Queue::fake();
            app()->instance(CommunicationService::class, new class extends CommunicationService {
                public function __construct() {}
                public function sendTemplated(string $key, Lead $lead, array $extraContext = [], ?string $department = null, ?string $extraCc = null, array $attachments = []): array {
                    verify($key === 'send_portal_credentials' && $lead->id === caseRecord('target')->id, 'Unexpected outgoing message intercepted.');
                    return ['email' => null, 'sms' => null];
                }
            });
            $session = [];
            requestAs($session, 'GET', '/login');
            [$login] = requestAs($session, 'POST', '/login', accountPayload('admin'));
            verify($login->isRedirect() && Auth::user()?->email === caseEmail('admin'), 'The staging staff account could not sign in.');
            $target = caseRecord('target');
            $prior = caseRecord('former');
            $data = [
                'reviewed_email' => $target->email,
                'release_revoked_case_id' => $prior->id,
                'family_case_ids' => [caseRecord('partner')->id],
            ];
            [$response, $request] = requestAs($session, 'POST', "/admin/leads/{$target->id}/portal-invitation/generate-credentials", $data);
            $credentials = $request->session()->get('generated_credentials');
            verify($response->isRedirect() && ($credentials['email'] ?? null) === $target->email, 'Recovery did not generate credentials. HTTP '.$response->getStatusCode().' '.$request->session()->get('errors')?->first());
            $new = $target->portalUser()->sole();
            $old = $prior->portalUser()->sole();
            verify($old->role === User::ROLE_REVOKED_LEAD && !$old->is_active && str_ends_with($old->email, '@portal.invalid'), 'Old login remains usable.');
            verify(caseRecord('partner')->family_assessment_user_id === $new->id, 'Wrong linked case.');
            verify(caseRecord('excluded')->family_assessment_user_id === null, 'Unapproved case was linked.');
            verify(ActivityLog::where('action', 'portal_invitation.revoked_email_released')->where('user_id', Auth::id())
                ->where('properties->new_case_id', $target->id)->exists(), 'Recovery is missing its audit event.');
            $result = ['email' => $new->email, 'password' => $credentials['password']];
            break;
        case 'cleanup':
            $cases = Lead::withTrashed()->where('lead_id', 'like', $prefix.'-%')->get();
            $caseIds = $cases->modelKeys();
            $users = User::withTrashed()->whereIn('lead_id', $caseIds)
                ->orWhereIn('email', [caseEmail('admin'), caseEmail('protected')])->get();
            $userIds = $users->modelKeys();
            DB::transaction(function () use ($prefix, $caseIds, $users, $userIds) {
                DB::table('sessions')->whereIn('user_id', $userIds)->delete();
                ActivityLog::whereIn('user_id', $userIds)->delete();
                Lead::withTrashed()->whereIn('id', $caseIds)->update([
                    'family_assessment_user_id' => null, 'portal_invitation_approved_by' => null, 'portal_invitation_requested_by' => null,
                ]);
                $users->each(fn (User $user) => $user->forceDeleteQuietly());
                Lead::withTrashed()->whereIn('id', $caseIds)->get()->each(fn (Lead $lead) => $lead->forceDeleteQuietly());
                VisaType::where('code', $prefix)->delete();
            });
            $result = ['cleaned' => true];
            break;
        default:
            throw new RuntimeException('Unknown QA mode.');
    }
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Fixture '.$mode.' failed at line '.$error->getLine().': '.$error::class.
        ($error::class === RuntimeException::class ? ' '.$error->getMessage() : '')."\n");
    exit(1);
}
