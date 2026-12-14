<?php
use App\Http\Controllers\SchoolController;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

if (realpath(getcwd()) !== '/var/www/epathways-production') exit(1);
$source = json_decode(file_get_contents('.deployment-source.json'), true, flags: JSON_THROW_ON_ERROR);
if (($source['commit'] ?? null) !== getenv('EXPECTED_DEPLOYMENT')) throw new RuntimeException('Expected production revision was not verified.');

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (DB::connection()->getDatabaseName() !== 'epathways_production') throw new RuntimeException('Unexpected database.');

$named = ['dev@dimmigration.co', 'dinah@luvep.com', 'eireen@dimmigration.co'];
$configured = config('modules.school_agreement_accounts');
sort($configured);
if ($named !== $configured) throw new RuntimeException('Unexpected account allowlist.');
$granted = User::where('school_agreement_access', true)->orderBy('email')->get();
if ($named !== $granted->map(fn ($u) => strtolower($u->email))->sort()->values()->all()) {
    throw new RuntimeException('Production agreement grants did not match only the three approved accounts.');
}

$controller = app(SchoolController::class);
$probe = function (User $user, string $base, bool $expected, bool $preview = false) use ($controller) {
    // Use a guaranteed absent primary key. This tests the access boundary without opening a school agreement.
    $request = Request::create('https://luvep.com'.$base.'/schools/0/agreement');
    $request->setUserResolver(fn () => $user);
    if ($preview) $request->attributes->set('user_view_actor', $user);
    try {
        $controller->downloadAgreement($request, 0);
        throw new RuntimeException('Unexpected agreement response.');
    } catch (ModelNotFoundException $e) {
        if (! $expected) throw new RuntimeException('An unapproved account passed the access guard.');
    } catch (HttpExceptionInterface $e) {
        if ($expected || $e->getStatusCode() !== 403) throw new RuntimeException('Unexpected authorization result.');
    }
};

foreach ($granted as $user) {
    foreach (['/admin', '/portal/education'] as $base) {
        $probe($user, $base, true);
        $probe($user, $base, false, true);
    }
}
foreach (['admin', 'super_admin', 'education'] as $role) {
    $user = User::where('role', $role)->where('is_active', true)->where('school_agreement_access', false)->firstOrFail();
    foreach (['/admin', '/portal/education'] as $base) $probe($user, $base, false);
}
echo "PASS: Production grants match exactly the three approved user records. Both contexts allow the named accounts past authorization and deny other Admin, Super Admin, Education and user-view sessions. No agreement contents read.\n";
