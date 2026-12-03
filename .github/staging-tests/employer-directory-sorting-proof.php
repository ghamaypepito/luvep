<?php

use App\Models\ImmigrationEmployer;
use App\Models\ImmigrationJobCheck;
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
$run = getenv('STAGE_FIXTURE_RUN');
$mode = getenv('STAGE_FIXTURE_MODE');
if (rtrim((string) config('app.url'), '/') !== $origin || ! preg_match('/^\d+-\d+$/', $run ?: '')) {
    exit(1);
}

$email = "qa-employer-stages-{$run}@example.test";
$identifier = "QA-STAGES-{$run}";
$legalName = 'Staging QA Employer';
$jobName = 'Synthetic Job Check';
$examples = [
    ['legal_name' => 'Staging QA Bakery', 'employer_identifier' => $identifier.'-B',
        'stage' => 'withdrawn', 'contact_email' => "qa-bakery-{$run}@example.test"],
    ['legal_name' => 'Staging QA Workshop', 'employer_identifier' => $identifier.'-C',
        'stage' => 'job_check_lodged', 'contact_email' => "qa-workshop-{$run}@example.test",
        'portal_requested_at' => now()],
];
$employer = fn () => ImmigrationEmployer::where('employer_identifier', $identifier)->where('legal_name', $legalName);
try {
    if ($mode === 'setup') {
        $fixture = DB::transaction(function () use ($email, $identifier, $legalName, $jobName, $employer, $origin, $examples, $run) {
            if ($employer()->exists() || User::withTrashed()->where('email', $email)->exists()) {
                throw new RuntimeException('Fixture already exists.');
            }
            $password = Str::random(48);
            $actor = User::createQuietly(['name' => 'Staging QA Manager', 'email' => $email,
                'password' => $password, 'role' => 'immigration_manager', 'is_active' => true]);
            $record = ImmigrationEmployer::create(['legal_name' => $legalName, 'employer_identifier' => $identifier,
                'stage' => 'for_assessment']);
            ImmigrationJobCheck::create(['employer_id' => $record->id, 'assigned_to' => $actor->id,
                'created_by' => $actor->id, 'role_title' => $jobName, 'stage' => 'intake', 'details' => []]);
            foreach ($examples as $example) {
                $sample = ImmigrationEmployer::createQuietly($example);
                $sample->forceFill([
                    'priority' => $sample->stage === 'job_check_lodged' ? 'urgent' : null,
                    'updated_at' => $sample->stage === 'withdrawn' ? now()->subDay() : now()->subDays(2),
                ])->saveQuietly();
                if ($sample->stage === 'job_check_lodged') {
                    (new User())->forceFill(['name' => 'Staging QA Employer Portal', 'email' => "qa-portal-{$run}@example.test",
                        'password' => Str::random(48), 'role' => User::ROLE_EMPLOYER, 'is_active' => true,
                        'immigration_employer_id' => $sample->id])->saveQuietly();
                }
            }
            $record->forceFill(['priority' => 'high', 'referred_to' => $actor->id, 'updated_by' => $actor->id,
                'update_summary' => 'Employer referred','contact_email' => "qa-employer-{$identifier}@example.test"])->saveQuietly();

            return compact('origin', 'email', 'password', 'identifier', 'legalName', 'jobName') + ['employerId' => $record->id];
        });
        echo json_encode($fixture, JSON_THROW_ON_ERROR);
    } elseif ($mode === 'verify') {
        $record = $employer()->sole();
        $job = $record->jobChecks()->where('role_title', $jobName)->sole();
        if ($record->stage !== 'endorsed' || $job->stage !== 'intake') {
            throw new RuntimeException('Employer stage did not persist independently.');
        }
        echo "PASS: Employer stage saved as Endorsed, and the linked Job Check stayed at Intake and onboarding.\n";
    } elseif ($mode === 'cleanup') {
        DB::transaction(function () use ($email, $employer, $jobName, $examples, $run) {
            User::where('email', "qa-portal-{$run}@example.test")->first()?->forceFill([
                'is_active' => false, 'remember_token' => null, 'password' => Str::random(56),
            ])->saveQuietly();
            $record = $employer()->first();
            if ($record) {
                $record->jobChecks()->where('role_title', $jobName)->delete();
                $record->delete();
            }
            foreach ($examples as $example) {
                ImmigrationEmployer::where('employer_identifier', $example['employer_identifier'])
                    ->where('legal_name', $example['legal_name'])->delete();
            }
            User::where('email', $email)->first()?->forceFill([
                'is_active' => false, 'remember_token' => null, 'password' => Str::random(56),
            ])->saveQuietly();
        });
        echo "Removed the synthetic employer and Job Check and disabled the temporary test account.\n";
    } else {
        exit(1);
    }
} catch (Throwable $error) {
    fwrite(STDERR, "Staging Employer stage verification {$mode} failed (".get_class($error).").\n");
    exit(1);
}
