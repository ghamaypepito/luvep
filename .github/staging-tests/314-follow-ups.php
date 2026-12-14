<?php

use App\Models\Lead;
use App\Models\User;
use App\Services\Reports\ReportPeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin
    || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}
$email = "qa-314-follow-up-{$run}@example.test";
$observerEmail = "qa-314-observer-{$run}@example.test";
$leadEmail = "qa-314-lead-{$run}@example.test";
$role = User::ROLE_IMMIGRATION_MANAGER;

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($email, $observerEmail, $leadEmail, $role) {
            foreach (User::whereIn('email', [$email, $observerEmail])->where('role', $role)->get() as $user) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            Lead::withoutEvents(fn () => Lead::where('email', $leadEmail)->where('last_name', 'QA Fixture')->get()->each->forceDelete());
        });
        echo "Temporary logins disabled and synthetic lead removed.\n";
        exit(0);
    }

    if (! hash_equals((string) getenv('QA_SOURCE_HASH'), hash_file('sha256', 'app/Http/Controllers/Immigration/LeadFollowUpController.php'))) {
        throw new RuntimeException('Expected PR 314 controller is not deployed.');
    }
    $activityDate = now(ReportPeriod::TIMEZONE)->subDay()->toDateString();
    if ($mode === 'setup') {
        $password = Str::random(56);
        $observerPassword = Str::random(56);
        $leadId = DB::transaction(function () use ($email, $password, $observerEmail, $observerPassword, $leadEmail, $role) {
            User::withoutEvents(fn () => User::create([
                'name' => 'Follow-up QA Manager', 'email' => $email, 'password' => $password, 'role' => $role, 'is_active' => true,
            ]));
            User::withoutEvents(fn () => User::create([
                'name' => 'Follow-up QA Observer', 'email' => $observerEmail, 'password' => $observerPassword, 'role' => $role, 'is_active' => true,
            ]));
            return Lead::withoutEvents(fn () => Lead::create([
                'first_name' => 'Follow-up', 'last_name' => 'QA Fixture', 'email' => $leadEmail, 'status' => 'New Leads',
            ]))->id;
        });

        echo json_encode(compact('origin', 'email', 'password', 'observerEmail', 'observerPassword', 'leadId', 'activityDate'), JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($mode !== 'verify') {
        exit(1);
    }
    $author = User::where('email', $email)->where('role', $role)->sole();
    $notes = Lead::where('email', $leadEmail)->sole()->notes()->orderBy('id')->get();
    if ($notes->count() !== 4
        || $notes->pluck('follow_up_activity')->all() !== ['contacted', 'follow_up', 'response', 'contacted']
        || $notes->take(3)->contains(fn ($note) => $note->follow_up_on?->toDateString() !== $activityDate)
        || $notes->contains(fn ($note) => (int) $note->user_id !== $author->id)) {
        throw new RuntimeException('The original notes, their author, or the new-entry regression check did not reconcile.');
    }
    echo "Staging database confirmed three original notes plus one new follow-up, all attributed to the correct author.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging follow-up fixture failed ('.$error::class.').'.PHP_EOL);
    exit(1);
}
