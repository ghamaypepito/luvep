<?php

use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

$email = fn ($role) => "qa-pending-{$role}-{$run}@example.test";
$slug = "qa-pending-fixes-{$run}";
$roles = ['education', 'accommodation'];

try {
    if ($mode === 'setup') {
        $allowlisted = new User(['email' => 'alane@ferdzservices.com', 'role' => 'accommodation', 'is_active' => true]);
        $standard = new User(['email' => $email('accommodation'), 'role' => 'accommodation', 'is_active' => true]);
        if (! $allowlisted->canSeeModule('accommodation_finance') || $standard->canSeeModule('accommodation_finance')) {
            fwrite(STDERR, "Finance access configuration did not match expectations.\n");
            exit(1);
        }
        if (! Schema::hasColumn('accommodation_eoi_submissions', 'archived_at')
            || ! Schema::hasColumn('media_files', 'display_name')) {
            fwrite(STDERR, "The expected staging migration columns were missing.\n");
            exit(1);
        }
        fwrite(STDERR, "PASS #240 staging configuration allows the corrected account and denies a regular staff account. Onboarding and Media Drive schemas verified.\n");
        $fixture = DB::transaction(function () use ($roles, $email, $slug, $origin) {
            $fixture = compact('origin');
            if (School::where('slug', $slug)->exists()) {
                throw new RuntimeException('This fixture already exists.');
            }
            $school = School::create(['name' => 'Staging QA School', 'slug' => $slug, 'status' => 'inactive',
                'contacts' => [['name' => 'QA Contact', 'email' => 'school-contact@example.test']]]);
            $fixture['schoolId'] = $school->id;
            foreach ($roles as $role) {
                $address = $email($role);
                $password = Str::random(48);
                User::createQuietly(['name' => 'Staging QA Staff', 'email' => $address,
                    'password' => $password, 'role' => $role, 'is_active' => true]);
                $fixture[$role] = ['email' => $address, 'password' => $password];
            }

            return $fixture;
        });
        echo json_encode($fixture, JSON_THROW_ON_ERROR);
    } elseif ($mode === 'cleanup') {
        foreach ($roles as $role) {
            User::where('email', $email($role))->first()?->forceFill([
                'is_active' => false, 'remember_token' => null, 'password' => Str::random(56),
            ])->saveQuietly();
        }
        School::where('slug', $slug)->delete();
        echo "Cleaned up the synthetic school and disabled the temporary accounts.\n";
    } else {
        exit(1);
    }
} catch (Throwable $error) {
    fwrite(STDERR, "Staging fixture {$mode} failed (".get_class($error).").\n");
    exit(1);
}
