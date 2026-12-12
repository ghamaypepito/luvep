<?php

use App\Models\{ActivityLog, Lead, MessageLog, Program, School, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$mode = getenv('STUDENT_QA_MODE');
$run = getenv('STUDENT_QA_RUN');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}

$marker = 'qa-t4pug9-'.$run;
$email = $marker.'-staff@example.test';
$studentEmail = $marker.'-student@example.test';
$name = 'QA Student List '.$run;
$schools = ['QA Harbour School '.$run, 'QA Summit School '.$run];
$titles = ['QA Applied Computing '.$run, 'QA Business Studies '.$run];
$comments = ['Confirmed the planned intake with the student.', 'Follow up after the school processes the application.'];
$legacy = 'Synthetic spreadsheet comment retained.';
$drive = 'https://drive.google.com/drive/folders/qa-student-list-example';

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($email, $studentEmail, $marker, $schools) {
            if ($user = User::where('email', $email)->where('role', 'education')->first()) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }

            if ($lead = Lead::withTrashed()->where('email', $studentEmail)->first()) {
                ActivityLog::where('properties->subject_type', 'Lead')->where('properties->subject_id', $lead->id)->delete();
                Lead::withoutEvents(fn () => $lead->forceDelete());
            }
            Program::whereIn('slug', [$marker.'-0', $marker.'-1'])->where('status', 'draft')->delete();
            School::whereIn('name', $schools)->delete();
        });
        echo "Synthetic student and catalogue records removed. Temporary staff login disabled.\n";
        exit;
    }

    if (! hash_equals(getenv('STUDENT_QA_HASH') ?: '', hash_file('sha256', 'app/Http/Controllers/Portal/EducationController.php'))
        || ! hash_equals(getenv('STUDENT_QA_LIST_HASH') ?: '', hash_file('sha256', 'resources/js/pages/portal/education/Students.jsx'))) {
        throw new RuntimeException('Staging revision mismatch');
    }

    if ($mode === 'verify') {
        $lead = Lead::where('email', $studentEmail)->firstOrFail();
        $plan = $lead->studyPlans()->sole();
        $expectedIntakes = [['program' => $titles[0], 'intake' => '2027-02-15'], ['program' => $titles[1], 'intake' => '2027-07-19']];
        $savedIntakes = array_map(fn (array $row) => ['program' => $row['program'] ?? null, 'intake' => $row['intake'] ?? null], $plan->program_intakes ?? []);
        $checks = [
            'both programme and school assignments' => $plan->preferred_course === implode(' · ', $titles) && $plan->program_schools === $schools,
            'independent planned intakes' => $savedIntakes === $expectedIntakes,
            'IELTS result' => $plan->english_test_type === 'IELTS' && $plan->english_test_taken && (string) $plan->score_overall === '6.5',
            'actual start' => data_get($lead->education_notes, 'actual_course_started_on') === '2027-02-16',
            'existing stage and contact' => $lead->education_stage === 'Pre-Screening Done' && $lead->email === $studentEmail,
            'inline fields' => $lead->student_payment === 'NZD 250' && $lead->student_coop === 'Yes' && $lead->student_oop === 'Pending' && $lead->student_gdrive_link === $drive,
            'separate notes and original comment' => $lead->student_comments === $legacy && $lead->notes()->orderBy('id')->pluck('body')->all() === $comments,
            'document status' => data_get($lead->document_checklist['pers.passport'] ?? [], 'status') === 'under_review',
            'no proposals or messages' => ! $lead->proposals()->exists() && ! MessageLog::whereIn('recipient_type', ['lead', Lead::class])->where('recipient_id', $lead->id)->exists(),
        ];
        $failed = array_keys(array_filter($checks, fn ($ok) => ! $ok));
        if ($failed) {
            fwrite(STDERR, "Failed staging persistence checks: ".implode(', ', $failed)."\n");
            exit(1);
        }
        echo 'PASS: '.implode(', ', array_keys($checks)).".\n";
        exit;
    }

    if ($mode !== 'setup' || User::withTrashed()->where('email', $email)->exists()
        || Lead::withTrashed()->where('email', $studentEmail)->exists()
        || Program::whereIn('slug', [$marker.'-0', $marker.'-1'])->exists()) {
        throw new RuntimeException('Fresh staging fixture required');
    }

    $password = Str::random(56);
    $id = DB::transaction(function () use ($email, $password, $studentEmail, $name, $marker, $titles, $schools, $legacy) {
        User::withoutEvents(fn () => User::create([
            'name' => 'Education Staging QA', 'email' => $email, 'password' => $password, 'role' => 'education', 'is_active' => true,
        ]));
        foreach ($titles as $index => $title) {
            $slug = $marker.'-'.$index;
            $school = School::withoutEvents(fn () => School::create(['name' => $schools[$index], 'slug' => $slug, 'status' => 'active']));
            Program::withoutEvents(fn () => Program::create([
                'title' => $title, 'slug' => $slug, 'level' => 7, 'school_id' => $school->id, 'category' => 'bachelors', 'status' => 'draft',
            ]));
        }

        return Lead::withoutEvents(fn () => Lead::create([
            'first_name' => 'QA Student List', 'last_name' => substr($name, strlen('QA Student List ')), 'email' => $studentEmail,
            'education_stage' => 'Pre-Screening Done', 'status' => 'New Leads', 'is_student' => true, 'student_comments' => $legacy,
        ]))->id;
    });

    echo json_encode(compact('origin', 'email', 'password', 'name', 'titles', 'schools', 'comments', 'legacy', 'drive', 'id'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, "Staging student fixture failed ($mode): ".$error::class."\n");
    exit(1);
}
