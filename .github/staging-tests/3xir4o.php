<?php

use App\Models\{ActivityLog, ImmigrationEmployer, ImmigrationEmployerDocument, ImmigrationJobCheck, User};
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\{DB, Storage};
use Illuminate\Support\Str;

$run = getenv('QA_RUN');
$origin = 'https://luvep.com';
if (realpath(getcwd()) !== '/var/www/epathways-production' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_production') {
    exit(1);
}

$key = "QA-LIVE-3XIR4O-{$run}";
$staffEmail = "qa-{$key}@example.test";
try {
    if (getenv('QA_MODE') === 'cleanup') {
        DB::transaction(function () use ($key, $staffEmail) {
            $ids = ImmigrationEmployer::where('employer_identifier', 'like', $key.'-%')->pluck('id');
            foreach (ImmigrationEmployerDocument::whereIn('employer_id', $ids)->get() as $document) {
                Storage::disk('employer_private')->delete($document->storage_path);
                $document->delete();
            }
            ActivityLog::whereIn('properties->employer_id', $ids)->where('action', 'like', 'immigration_employer.%')->delete();
            ImmigrationJobCheck::whereIn('employer_id', $ids)->delete();
            ImmigrationEmployer::whereIn('id', $ids)->delete();
            if ($staff = User::where('email', $staffEmail)->first()) {
                DB::table('sessions')->where('user_id', $staff->id)->delete();
                $staff->forceDeleteQuietly();
            }
        });
        exit;
    }
    if (getenv('QA_MODE') !== 'setup'
        || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'resources/js/pages/portal/immigration/EmployerDirectory.jsx'))) {
        throw new RuntimeException('Wrong production release.');
    }

    $fixture = DB::transaction(function () use ($origin, $key, $staffEmail) {
        $password = Str::random(64);
        $staff = User::withoutEvents(fn () => User::create([
            'name' => 'Employer QA Administrator', 'email' => $staffEmail, 'password' => $password,
            'role' => User::ROLE_ADMIN, 'is_active' => true,
        ]));
        $ids = [];
        foreach ([
            ['QA Aroha Produce Ltd', "QA Orchard {$key}", 'approved_job_check', 'high'],
            ['QA Harbour Hospitality Ltd', 'Harbour Kitchen', 'for_assessment', 'medium'],
            ['QA Southern Freight Ltd', 'Southern Freight', 'approved_job_check', 'done'],
            ['QA Westhaven Services Ltd', 'Westhaven Services', 'approved_job_check', 'high'],
        ] as $index => [$legal, $trading, $stage, $priority]) {
            $employer = ImmigrationEmployer::create([
                'legal_name' => $legal, 'trading_name' => $trading, 'employer_identifier' => $key.'-'.$index,
                'stage' => $stage, 'priority' => $priority,
                'accreditation_type' => 'standard', 'accreditation_expires_on' => '2028-05-28',
                'approved_positions' => 2, 'business_activity' => 'Pack and distribute fresh produce.',
                'contact_name' => 'QA Employer Contact', 'contact_email' => "employer-{$index}-{$key}@example.test",
                'internal_notes' => 'Synthetic QA record. Accreditation confirmed with the employer.',
            ]);
            $employer->forceFill([
                'referred_to' => $index === 0 ? $staff->id : null,
                'archived_at' => $index === 3 ? now() : null,
                'updated_by' => $staff->id, 'update_summary' => 'Employer added',
            ])->save();
            $ids[] = $employer->id;
        }
        $job = ImmigrationJobCheck::create([
            'employer_id' => $ids[0], 'assigned_to' => $staff->id, 'created_by' => $staff->id,
            'role_title' => 'Orchard Supervisor', 'stage' => 'approved', 'details' => [],
        ]);

        return compact('origin', 'key', 'ids', 'staffEmail', 'password') + ['staffId' => $staff->id, 'jobId' => $job->id];
    });
    echo json_encode($fixture, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Production fixture error: '.$error::class.' at line '.$error->getLine().PHP_EOL);
    exit(1);
}
