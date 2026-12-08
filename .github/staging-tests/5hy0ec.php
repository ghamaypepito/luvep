<?php

use App\Models\DtrEntry;
use App\Models\DtrSetting;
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
$run = getenv('DTR_QA_RUN');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}
$email = "qa-5hy0ec-{$run}@example.test";
$today = now('Pacific/Auckland')->toDateString();
$past = now('Pacific/Auckland')->subDay()->toDateString();
$remarks = 'Original staging remark. Keep the inspection checklist attached to the day.';
$staff = fn () => User::where('email', $email)->where('role', 'accommodation');

try {
    $mode = getenv('DTR_QA_MODE');
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($staff) {
            if ($user = $staff()->first()) {
                DtrEntry::where('user_id', $user->id)->delete();
                DtrSetting::where('user_id', $user->id)->delete();
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
        });
        echo "Synthetic DTR and notes removed and temporary staging access disabled.\n";
        exit;
    }
    if (! DB::table('migrations')->where('migration', '2026_12_08_090000_create_dtr_entry_notes_table')->exists()
        || ! hash_equals(getenv('DTR_QA_HASH') ?: '', hash_file('sha256', 'app/Http/Controllers/DtrController.php'))) {
        throw new RuntimeException('Staging build or migration precondition failed');
    }
    if ($mode === 'history') {
        $entry = DtrEntry::where('user_id', $staff()->sole()->id)->sole();
        if ($entry->work_date->toDateString() !== $today || $entry->remarks !== $remarks || $entry->notes()->count() !== 2) {
            throw new RuntimeException('Unexpected synthetic DTR data');
        }
        // Simulate the next day for the disposable fixture without changing the system clock.
        $entry->update(['work_date' => $past]);
        exit;
    }
    if ($mode !== 'setup' || User::withTrashed()->where('email', $email)->exists()) {
        throw new RuntimeException('Unexpected fixture setup');
    }
    $password = Str::random(56);
    DB::transaction(function () use ($email, $password, $today, $remarks) {
        $user = User::withoutEvents(fn () => User::create([
            'name' => 'Accommodation QA', 'email' => $email, 'password' => $password,
            'role' => 'accommodation', 'is_active' => true,
        ]));
        DtrSetting::create(['user_id' => $user->id, 'timezone' => 'Pacific/Auckland', 'is_complete' => true]);
        DtrEntry::create([
            'user_id' => $user->id, 'work_date' => $today, 'remarks' => $remarks,
            'tasks' => [['task' => 'Prepare inspection checklist', 'status' => 'done']],
        ]);
    });
    echo json_encode(compact('origin', 'email', 'password', 'today', 'past', 'remarks'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging DTR fixture failed ('.$error::class.").\n");
    exit(1);
}
