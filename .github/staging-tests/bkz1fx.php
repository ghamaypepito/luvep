<?php

use App\Models\{Lead, Program, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('SHORTLIST_QA_RUN');
$mode = getenv('SHORTLIST_QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}

$marker = 'qa-bkz1fx-'.$run;
$email = $marker.'-staff@example.test';
$studentEmail = $marker.'-student@example.test';

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($email, $studentEmail) {
            if ($staff = User::where('role', 'education')->where('email', $email)->first()) {
                $staff->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $staff->id)->delete();
            }
            if ($lead = Lead::where('email', $studentEmail)->where('last_name', 'QA Student')->first()) {
                $lead->updateQuietly(['proposed_program_ids' => null]);
                $lead->deleteQuietly();
            }
        });
        echo "Archived the test student and disabled temporary Education staff access.\n";
        exit;
    }

    if ($mode !== 'setup'
        || ! hash_equals(getenv('SHORTLIST_QA_HASH') ?: '', hash_file('sha256', 'resources/js/components/leads/LeadOverviewStrips.jsx'))
        || User::withTrashed()->where('email', $email)->exists()
        || Lead::withTrashed()->where('email', $studentEmail)->exists()) {
        throw new RuntimeException('Expected staging build and fresh fixture required');
    }

    $program = Program::query()->where('title', 'like', 'Master of %')
        ->orderBy('title')->orderBy('id')->firstOrFail(['id', 'title']);
    $title = $program->title;
    $password = Str::random(56);
    $studentId = DB::transaction(function () use ($email, $password, $studentEmail) {
        User::createQuietly([
            'name' => 'Education Staging QA', 'email' => $email, 'password' => $password,
            'role' => 'education', 'is_active' => true,
        ]);
        return Lead::createQuietly([
            'first_name' => 'Shortlist', 'last_name' => 'QA Student', 'email' => $studentEmail,
            'status' => 'New Leads', 'is_student' => true, 'student_converted_at' => now()->subYears(2),
            'education_stage' => 'School Enrolment', 'source' => 'staff',
        ])->id;
    });
    echo json_encode(compact('origin', 'email', 'password', 'studentId', 'title'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, "Staging shortlist verification failed ($mode): ".$error::class."\n");
    exit(1);
}
