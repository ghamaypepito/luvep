<?php

use App\Models\School;
use App\Models\SchoolWorkspaceRecord;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('SCHOOL_NOTES_QA_RUN');
$mode = getenv('SCHOOL_NOTES_QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}

$users = [
    'education' => "qa-school-notes-education-{$run}@example.test",
    'sales' => "qa-school-notes-sales-{$run}@example.test",
];
$schools = [
    'first' => "rf7vlq-test-school-a-{$run}",
    'second' => "rf7vlq-test-school-b-{$run}",
];

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($users, $schools) {
            $accounts = User::whereIn('email', array_values($users))->get();
            $schoolIds = School::whereIn('slug', array_values($schools))->pluck('id');
            $accountIds = $accounts->modelKeys();

            SchoolWorkspaceRecord::whereIn('school_id', $schoolIds)
                ->whereIn('created_by', $accountIds)
                ->where('kind', SchoolWorkspaceRecord::KIND_NOTE)
                ->delete();
            School::whereIn('id', $schoolIds)->delete();
            foreach ($accounts as $user) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
            }
            DB::table('sessions')->whereIn('user_id', $accountIds)->delete();
        });
        echo "Temporary staging schools and notes removed and test accounts disabled.\n";
        exit;
    }

    $source = 'resources/js/pages/portal/education/SchoolWorkspace.jsx';
    $controller = 'app/Http/Controllers/SchoolWorkspaceController.php';
    if ($mode !== 'setup' || ! SchoolWorkspaceRecord::available()
        || ! hash_equals(getenv('SCHOOL_NOTES_QA_SOURCE_HASH') ?: '', hash_file('sha256', $source))
        || ! hash_equals(getenv('SCHOOL_NOTES_QA_CONTROLLER_HASH') ?: '', hash_file('sha256', $controller))
        || User::withTrashed()->whereIn('email', array_values($users))->exists()
        || School::whereIn('slug', array_values($schools))->exists()) {
        exit(1);
    }

    $fixture = DB::transaction(function () use ($origin, $users, $schools) {
        $fixture = ['origin' => $origin];
        foreach ($users as $role => $email) {
            $password = Str::random(52);
            $staff = new User;
            $staff->forceFill([
                'name' => $role === 'education' ? 'Education QA' : 'Sales QA',
                'email' => $email,
                'password' => $password,
                'role' => $role,
                'is_active' => true,
                'portal_access' => $role === 'sales' ? ['education'] : [],
            ])->saveQuietly();
            $fixture['users'][$role] = compact('email', 'password');
        }
        foreach ($schools as $key => $slug) {
            $name = $key === 'first' ? 'Sample Partner School A' : 'Sample Partner School B';
            $school = School::create(['name' => $name, 'slug' => $slug]);
            $fixture['schools'][$key] = ['id' => $school->id, 'name' => $name];
        }

        return $fixture;
    });

    echo json_encode($fixture, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, "School Notes staging fixture {$mode} failed (".$error::class.").\n");
    exit(1);
}
