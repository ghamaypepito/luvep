<?php

use App\Http\Controllers\Admin\AffiliatePortalInvitationController;
use App\Mail\AffiliatePortalSetup;
use App\Models\ActivityLog;
use App\Models\AffiliateApplication;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

function requireCheck(bool $condition, string $label): void
{
    if (! $condition) {
        throw new RuntimeException($label);
    }
}

requireCheck(realpath(getcwd()) === '/var/www/epathways-production', 'Unexpected directory');
$deployment = json_decode(file_get_contents('.deployment-source.json'), true, flags: JSON_THROW_ON_ERROR);
requireCheck(($deployment['commit'] ?? null) === getenv('EXPECTED_DEPLOYMENT'), 'Unexpected deployed revision');

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
requireCheck(DB::connection()->getDatabaseName() === 'epathways_production', 'Unexpected database');
$routeName = 'admin.portal-invitations.affiliates.grant-early-access';
$route = app('router')->getRoutes()->getByName($routeName);
requireCheck($route && in_array('POST', $route->methods(), true), 'Missing grant route');
requireCheck($route->getActionName() === AffiliatePortalInvitationController::class.'@grantEarlyAccess', 'Unexpected grant handler');
requireCheck(! array_diff(['portal:admin', 'can:administer-accounts', 'module:portal_invitation'], $route->gatherMiddleware()), 'Missing route authorization middleware');

$admin = User::query()->whereIn('role', ['admin', 'super_admin'])->where('is_active', true)->firstOrFail();
$staff = User::query()->where('role', 'education')->where('is_active', true)->firstOrFail();
$controller = app(AffiliatePortalInvitationController::class);
$reason = 'Production verification with a disposable record';
$email = 'qa-vbgybx-'.Str::lower(Str::random(20)).'@example.test';

Mail::fake();
DB::beginTransaction();
try {
    $partner = User::withoutEvents(fn () => User::create([
        'name' => 'Disposable affiliate verification',
        'email' => $email,
        'password' => Str::random(48),
        'role' => 'agent',
        'is_active' => false,
    ]));
    $application = AffiliateApplication::create([
        'uuid' => (string) Str::uuid(), 'user_id' => $partner->id,
        'name' => $partner->name, 'email' => $email, 'phone' => '000000000', 'location' => 'New Zealand',
        'decision' => 'approved', 'submitted_at' => now(), 'verified_at' => now(), 'consented_at' => now(),
        'portal_access_requested_at' => now(), 'portal_access_requested_by' => $staff->id,
    ]);
    $grant = function (User $actor, string $submittedReason) use ($controller, $partner, $routeName) {
        $request = Request::create(route($routeName, $partner), 'POST', ['reason' => $submittedReason]);
        $request->setUserResolver(fn () => $actor);
        auth()->setUser($actor);
        return $controller->grantEarlyAccess($request, $partner);
    };

    try {
        $grant($staff, $reason);
        throw new RuntimeException('Education staff passed the grant guard');
    } catch (HttpExceptionInterface $error) {
        requireCheck($error->getStatusCode() === 403, 'Unexpected grant denial status');
    }
    try {
        $grant($admin, '');
        throw new RuntimeException('Blank reason was accepted');
    } catch (ValidationException $error) {
        requireCheck(isset($error->errors()['reason']), 'Missing required reason error');
    }
    requireCheck(! $partner->fresh()->is_active, 'A denied grant activated the partner');
    $grant($admin, $reason);

    $application->refresh();
    $audit = ActivityLog::query()->where('action', 'affiliate.portal_access.early_granted')
        ->where('entity_type', AffiliateApplication::class)->where('entity_id', $application->id)->sole();
    requireCheck($application->portal_access_approved_by === $admin->id && $application->portal_access_early_reason === $reason
        && $application->activated_at && $application->portal_access_sent_at && ! $application->agreement_id
        && ! $application->agreement_signed_at && $partner->fresh()->is_active, 'Application approval details did not persist');
    requireCheck($audit->user_id === $admin->id && ($audit->properties['reason'] ?? null) === $reason
        && $audit->created_at, 'Audit details did not persist');
    requireCheck(Mail::sent(AffiliatePortalSetup::class)->count() === 1, 'Expected a single intercepted setup email');
    $index = Request::create(route('admin.portal-invitations.affiliates.index'), 'GET', server: ['HTTP_X_INERTIA' => 'true']);
    $props = $controller->index()->toResponse($index)->getData(true)['props'];
    $invitation = collect($props['invitations']['data'])->firstWhere('id', $application->id);
    requireCheck($invitation && $invitation['approved_by'] === $admin->name && $invitation['approved_at']
        && $invitation['early_access_reason'] === $reason && $invitation['agreement_pending'], 'Invitation is missing approval details');
} finally {
    DB::rollBack();
}

requireCheck(! User::withTrashed()->where('email', $email)->exists()
    && ! AffiliateApplication::where('email', $email)->exists()
    && ! DB::table('password_reset_tokens')->where('email', $email)->exists(), 'Disposable verification data remained');
echo "PASS: Deployed production code denied Education, required a reason, and returned the approver, timestamp and reason in the audit entry and admin invitation. The disposable grant was rolled back and mail was intercepted.\n";