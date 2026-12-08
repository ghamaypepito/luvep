<?php

use App\Models\{ActivityLog, Lead, LeadNote, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('DRAFT_QA_RUN');
$mode = getenv('DRAFT_QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}

$email = "qa-ivf5kb-staff-{$run}@example.test";
$studentEmail = "qa-ivf5kb-student-{$run}@example.test";
$name = 'Draft Activity QA';
$notes = ['Confirmed next steps with the student.', 'Follow up after the programme review.'];
$staff = fn () => User::where('email', $email)->where('role', 'education');
$student = fn () => Lead::where('email', $studentEmail)->where('first_name', 'Draft')->where('last_name', 'Activity QA');

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($staff, $student, $notes) {
            if ($lead = $student()->first()) {
                LeadNote::where('lead_id', $lead->id)->whereIn('body', $notes)->delete();
                Lead::withoutEvents(fn () => $lead->delete());
            }
            if ($user = $staff()->first()) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
        });
        echo "Synthetic notes cleared, test student archived, and temporary staff access disabled.\n";
        exit;
    }

    if (! hash_equals(getenv('DRAFT_QA_HASH') ?: '', hash_file('sha256', 'app/Http/Controllers/LeadController.php'))) {
        throw new RuntimeException('Expected staging build is required');
    }

    if (in_array($mode, ['inspect', 'verify'], true)) {
        $lead = $student()->sole();
        $audit = ActivityLog::where('action', 'lead.resubmitted')
            ->where('properties->subject_id', $lead->id)
            ->where('properties->form_type', 'student-interest')->get();

        echo 'Storage draft audit rows: '.$audit->count().', with profile backfills: '
            .$audit->filter(fn ($log) => ! empty($log->properties['backfilled']))->count().".\n";
        if ($mode === 'inspect') {
            exit;
        }
        if ($audit->count() !== 4 || $audit->contains(fn ($log) => $log->properties['backfilled'] !== [])
            || $lead->education_stage !== 'On Hold' || ($lead->ai_analysis['school_name'] ?? null) !== 'Example School'
            || LeadNote::where('lead_id', $lead->id)->whereIn('body', $notes)->count() !== 2) {
            throw new RuntimeException('Unexpected persisted draft, note, or stage state');
        }
        echo "Staging confirmed four routine draft audit entries, both saved notes, and the saved Education stage update.\n";
        exit;
    }

    if ($mode !== 'setup' || User::withTrashed()->where('email', $email)->exists() || Lead::withTrashed()->where('email', $studentEmail)->exists()) {
        throw new RuntimeException('Unexpected staging fixture identity');
    }

    $password = Str::random(56);
    $leadId = DB::transaction(function () use ($email, $password, $studentEmail) {
        User::withoutEvents(fn () => User::create([
            'name' => 'Education Staging QA', 'email' => $email, 'password' => $password,
            'role' => 'education', 'is_active' => true,
        ]));
        $lead = Lead::withoutEvents(fn () => Lead::create([
            'first_name' => 'Draft', 'last_name' => 'Activity QA', 'email' => $studentEmail,
            'status' => 'New Leads', 'is_student' => true, 'student_converted_at' => now(),
            'education_stage' => 'School Enrolment', 'source' => 'staff',
        ]));

        return $lead->id;
    });
    echo json_encode(compact('origin', 'email', 'password', 'leadId', 'studentEmail', 'name', 'notes'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, "Staging draft verification failed ($mode): ".$error::class."\n");
    exit(1);
}
