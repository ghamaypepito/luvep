<?php
use App\Models\{Lead, Program, School, SchoolWorkspaceRecord, User};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Artisan, DB, Schema};
use Illuminate\Support\Str;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('PROFILE_QA_RUN');
$mode = getenv('PROFILE_QA_MODE');
if (realpath(getcwd()) !== '/var/www/epathways-staging' || rtrim(config('app.url'), '/') !== $origin
    || DB::connection()->getDatabaseName() !== 'epathways_staging' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}

$email = "qa-rkyarx-staff-{$run}@example.test";
$studentEmail = "qa-rkyarx-student-{$run}@example.test";
$schoolSlug = "qa-rkyarx-school-{$run}";
$staff = fn () => User::where('email', $email)->where('role', 'education');
$student = fn () => Lead::where('email', $studentEmail);
$recipientList = ['eireen.qa@example.test', 'dev.luvep.qa@example.test', 'dev.dimmigration.qa@example.test'];
$deliveries = 'education_course_completion_reminders';
$programmeName = 'QA Master of Management';
$schoolName = 'QA Harbour Business School';
$end = CarbonImmutable::today('Pacific/Auckland')->addMonthNoOverflow();
$endsOn = $end->toDateString();
$endLabel = $end->format('j M Y');

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($staff, $student, $schoolSlug, $programmeName) {
            $user = $staff()->first();
            $lead = $student()->first();
            if ($user && $lead) {
                SchoolWorkspaceRecord::where('lead_id', $lead->id)->where('created_by', $user->id)->delete();
                Lead::withoutEvents(fn () => $lead->delete());
            }
            if ($user) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            if ($school = School::where('slug', $schoolSlug)->first()) {
                Program::where('school_id', $school->id)->where('title', $programmeName)->delete();
                $school->delete();
            }
        });
        echo "Synthetic enrolment and delivery records removed; temporary access disabled.\n";
        exit;
    }

    if (! Schema::hasTable($deliveries)
        || ! DB::table('migrations')->where('migration', '2026_12_08_090000_create_education_course_completion_reminders')->exists()
        || ! hash_equals(getenv('PROFILE_QA_HASH') ?: '', hash_file('sha256', 'app/Console/Commands/EducationCourseCompletionReminders.php'))
        || config('education.course_completion_reminders.enabled')) {
        throw new RuntimeException('Staging build, migration or mail isolation precondition failed');
    }

    if ($mode === 'setup') {
        $password = Str::random(56);
        $leadId = DB::transaction(function () use ($email, $password, $studentEmail, $schoolSlug, $schoolName, $programmeName, $endsOn) {
            $user = User::withoutEvents(fn () => User::create([
                'name' => 'Education Staging QA', 'email' => $email, 'password' => $password,
                'role' => 'education', 'is_active' => true,
            ]));
            $lead = Lead::withoutEvents(fn () => Lead::create([
                'first_name' => 'Taylor', 'last_name' => 'QA Student', 'email' => $studentEmail,
                'is_student' => true, 'education_stage' => 'Started Course',
            ]));
            $school = School::create(['name' => $schoolName, 'slug' => $schoolSlug, 'status' => 'active']);
            $program = Program::withoutEvents(fn () => Program::create([
                'school_id' => $school->id, 'title' => $programmeName, 'level' => 9,
                'category' => 'masters', 'status' => 'draft',
            ]));
            SchoolWorkspaceRecord::create([
                'kind' => 'enrolment', 'lead_id' => $lead->id, 'school_id' => $school->id, 'program_id' => $program->id,
                'data' => ['status' => 'Currently Studying', 'intake' => 'Test intake', 'starts_on' => '2026-06-01', 'ends_on' => $endsOn],
                'created_by' => $user->id, 'updated_by' => $user->id,
            ]);
            return $lead->id;
        });
        echo json_encode(compact('origin', 'email', 'password', 'leadId', 'programmeName', 'schoolName', 'endLabel', 'recipientList'), JSON_THROW_ON_ERROR);
        exit;
    }

    if (! in_array($mode, ['first', 'repeat'], true)) {
        throw new RuntimeException('Unknown test mode');
    }
    $port = filter_var(getenv('PROFILE_QA_SMTP_PORT'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024, 'max_range' => 65535]]);
    if (! $port) {
        throw new RuntimeException('Test SMTP port is missing');
    }

    $lead = $student()->sole();
    $record = SchoolWorkspaceRecord::where('lead_id', $lead->id)->where('created_by', $staff()->sole()->id)->sole();
    if ($lead->education_stage !== 'Started Course' || $record->data['ends_on'] !== $endsOn) {
        throw new RuntimeException('Synthetic enrolment precondition failed');
    }

    SchoolWorkspaceRecord::addGlobalScope('staging-qa', fn ($query) => $query->whereKey($record->id));
    config([
        'education.course_completion_reminders.enabled' => true,
        'education.course_completion_reminders.recipients' => $recipientList,
        'mail.default' => 'rkyarx_test',
        'mail.mailers.rkyarx_test' => ['transport' => 'smtp', 'scheme' => 'smtp', 'host' => '127.0.0.1', 'port' => $port, 'timeout' => 10],
        'mail.from' => ['address' => 'education.qa@example.test', 'name' => 'Education Staging QA'],
        'services.contact.reply_to' => null,
    ]);

    $claims = DB::table($deliveries)->where('enrolment_id', $record->id)->where('ends_on', $endsOn);
    $countBefore = $mode === 'first' ? 0 : count($recipientList);
    if ((clone $claims)->count() !== $countBefore) {
        throw new RuntimeException('Unexpected delivery count before run');
    }
    if (Artisan::call('education:course-completion-reminders') !== 0
        || ! str_contains(Artisan::output(), 'Course completion reminders sent: '.(count($recipientList) - $countBefore).'.')
        || $claims->whereNotNull('sent_at')->whereIn('recipient', $recipientList)->count() !== count($recipientList)) {
        throw new RuntimeException('Unexpected reminder result');
    }
    echo $mode === 'first' ? "First run accepted three test emails.\n" : "Repeat run accepted zero emails. Three delivery records remain.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Staging QA failed ($mode): ".$error::class.' '.$error->getMessage()."\n");
    exit(1);
}