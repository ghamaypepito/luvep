<?php

use App\Models\Lead;
use App\Models\Program;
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
$run = getenv('PROFILE_QA_RUN');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}
$email = "qa-ar2g0n-staff-{$run}@example.test";
$studentEmail = "qa-ar2g0n-student-{$run}@example.test";
$staff = fn () => User::where('email', $email)->where('role', 'education');
$student = fn () => Lead::where('email', $studentEmail);
$slugs = ["qa-ar2g0n-harbour-{$run}", "qa-ar2g0n-summit-{$run}"];
$schools = ['Harbour Business School (test)', 'Summit Institute (test)'];
$programs = ['Master of Management (test)', 'Master of Applied Management (test)'];

try {
    $mode = getenv('PROFILE_QA_MODE');
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($staff, $student, $slugs, $schools, $programs) {
            if ($user = $staff()->first()) {
                if ($lead = $student()->first()) {
                    SchoolWorkspaceRecord::where('lead_id', $lead->id)->where('created_by', $user->id)->where('kind', 'enrolment')->delete();
                    Lead::withoutEvents(fn () => $lead->delete());
                }
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
                foreach ($slugs as $index => $slug) {
                    if ($school = School::where('slug', $slug)->where('name', $schools[$index])->first()) {
                        Program::where('school_id', $school->id)->where('title', $programs[$index])->delete();
                        $school->delete();
                    }
                }
            }
        });
        echo "Synthetic profile records cleared and temporary staging access disabled.\n";
        exit;
    }
    if (! SchoolWorkspaceRecord::available()
        || ! hash_equals(getenv('PROFILE_QA_HASH') ?: '', hash_file('sha256', 'app/Http/Controllers/SchoolWorkspaceController.php'))) {
        throw new RuntimeException('Staging build precondition failed');
    }
    if ($mode === 'verify') {
        $lead = $student()->sole();
        $record = SchoolWorkspaceRecord::where('lead_id', $lead->id)->where('kind', 'enrolment')->sole();
        if ($lead->education_stage !== 'Started Course' || $record->version !== 2
            || $record->school?->slug !== $slugs[1] || $record->program?->title !== $programs[1]
            || $record->data['intake'] !== '2025-12-03' || $record->data['starts_on'] !== '2025-12-04'
            || $record->data['ends_on'] !== '2026-11-04') {
            throw new RuntimeException('Unexpected saved enrolment');
        }
        if ($lead->referral !== 'Updated test referee' || $lead->agent_id !== null) {
            throw new RuntimeException('Unexpected saved referral or linked agent');
        }
        echo "The same School Workspace record holds the updated school, programme and dates.\n";
        exit;
    }
    if ($mode !== 'setup' || User::withTrashed()->where('email', $email)->exists()
        || Lead::withTrashed()->where('email', $studentEmail)->exists() || School::whereIn('slug', $slugs)->exists()) {
        throw new RuntimeException('Unexpected fixture setup');
    }
    $password = Str::random(56);
    [$leadId, $schoolIds, $programIds] = DB::transaction(function () use ($email, $password, $studentEmail, $schools, $programs, $slugs) {
        $user = User::withoutEvents(fn () => User::create([
            'name' => 'Education QA', 'email' => $email, 'password' => $password,
            'role' => 'education', 'is_active' => true,
        ]));
        $lead = Lead::withoutEvents(fn () => Lead::create([
            'first_name' => 'Taylor', 'last_name' => 'Student', 'email' => $studentEmail,
            'is_student' => true, 'education_stage' => 'School Enrolment', 'referral' => 'Original test referee',
        ]));
        $schoolIds = $programIds = [];
        foreach ($schools as $index => $name) {
            $school = School::create(['name' => $name, 'slug' => $slugs[$index], 'status' => 'active']);
            $program = Program::withoutEvents(fn () => Program::create([
                'school_id' => $school->id, 'title' => $programs[$index], 'level' => 9,
                'category' => 'masters', 'status' => 'draft',
            ]));
            $schoolIds[] = $school->id;
            $programIds[] = $program->id;
        }
        SchoolWorkspaceRecord::create([
            'kind' => 'enrolment', 'lead_id' => $lead->id, 'school_id' => $schoolIds[0], 'program_id' => $programIds[0],
            'data' => ['status' => 'Currently Studying', 'intake' => '2025-12-02', 'starts_on' => '2025-12-02', 'ends_on' => '2026-11-02'],
            'created_by' => $user->id, 'updated_by' => $user->id, 'version' => 1,
        ]);

        return [$lead->id, $schoolIds, $programIds];
    });
    echo json_encode(compact('origin', 'email', 'password', 'leadId', 'schoolIds', 'programIds', 'schools', 'programs'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging Education fixture failed ('.$mode.' / '.$error::class.").\n");
    exit(1);
}
