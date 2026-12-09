<?php

use App\Models\{Lead, MessageLog, Program, User};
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

$marker = 'qa-so2fcs-'.$run;
$email = $marker.'-staff@example.test';
$studentEmail = $marker.'-student@example.test';
$names = [
    'Master of Applied Management',
    'Graduate Diploma in Teaching (Secondary)',
    'Graduate Diploma in Information Technology',
    'Master of Management (Healthcare)',
    'Master of Business Informatics by Thesis',
];
$slugs = array_map(fn ($index) => $marker.'-program-'.$index, array_keys($names));
$student = fn () => Lead::where('email', $studentEmail)->where('last_name', 'QA Student');

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($email, $student, $studentEmail, $slugs) {
            if ($staff = User::where('role', 'education')->where('email', $email)->first()) {
                $staff->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $staff->id)->delete();
            }
            if ($record = $student()->first()) {
                MessageLog::where('recipient_type', 'lead')->where('recipient_id', $record->id)
                    ->where('recipient_address', $studentEmail)->delete();
                $record->updateQuietly(['proposed_program_ids' => null]);
                $record->deleteQuietly();
            }
            Program::whereIn('slug', $slugs)->where('status', 'draft')->delete();
        });
        echo "Archived the test student, removed the five draft programs and test contact, and disabled temporary staff access.\n";
        exit;
    }

    if ($mode !== 'setup'
        || ! hash_equals(getenv('SHORTLIST_QA_HASH') ?: '', hash_file('sha256', 'resources/js/components/leads/LeadOverviewStrips.jsx'))
        || User::withTrashed()->where('email', $email)->exists()
        || Lead::withTrashed()->where('email', $studentEmail)->exists()
        || Program::whereIn('slug', $slugs)->exists()) {
        throw new RuntimeException('Expected staging build and fresh fixture required');
    }

    $password = Str::random(56);
    $studentId = DB::transaction(function () use ($email, $password, $studentEmail, $names, $slugs) {
        User::createQuietly([
            'name' => 'Education Staging QA', 'email' => $email, 'password' => $password,
            'role' => 'education', 'is_active' => true,
        ]);
        $ids = [];
        foreach ($names as $index => $title) {
            $ids[] = Program::createQuietly([
                'title' => $title, 'slug' => $slugs[$index], 'level' => '7', 'location' => 'Auckland',
                'category' => 'bachelors', 'status' => 'draft',
            ])->id;
        }
        $lead = Lead::createQuietly([
            'first_name' => 'Shortlist', 'last_name' => 'QA Student', 'email' => $studentEmail,
            'status' => 'New Leads', 'is_student' => true, 'student_converted_at' => now(),
            'education_stage' => 'School Enrolment', 'source' => 'staff',
            'student_school' => 'Example Enrolled School', 'proposed_program_ids' => $ids,
        ]);
        MessageLog::createQuietly([
            'recipient_type' => 'lead', 'recipient_id' => $lead->id, 'recipient_address' => $studentEmail,
            'channel' => 'email', 'status' => 'sent', 'sent_at' => now()->subHour(),
            'subject' => 'Synthetic contact for staging verification',
        ]);

        return $lead->id;
    });

    echo json_encode(compact('origin', 'email', 'password', 'studentId', 'names'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, "Staging shortlist verification failed ($mode): ".$error::class."\n");
    exit(1);
}
