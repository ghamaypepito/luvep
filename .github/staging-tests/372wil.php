<?php

use App\Models\{ActivityLog, Lead, MessageLog, Program, School, SchoolWorkspaceRecord, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$mode = getenv('PROFILE_QA_MODE');
$run = getenv('PROFILE_QA_RUN');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}
$marker = 'qa-372wil-'.$run;
$email = $marker.'-education@example.test';
$addresses = [$marker.'-student@example.test', $marker.'-pipeline@example.test'];
$name = 'Profile QA Student';
$phone = '020 000 0000';
$location = 'Lower Hutt, New Zealand';
$title = 'Profile QA Programme '.$run;

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($email, $addresses, $marker) {
            if ($user = User::where('email', $email)->where('role', 'education')->first()) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            foreach (Lead::whereIn('email', $addresses)->get() as $lead) {
                ActivityLog::where('properties->subject_type', 'Lead')->where('properties->subject_id', $lead->id)->delete();
                SchoolWorkspaceRecord::where('kind', 'enrolment')->where('lead_id', $lead->id)->delete();
                Lead::withoutEvents(fn () => $lead->forceDelete());
            }
            Program::where('slug', $marker)->where('status', 'draft')->delete();
            School::where('name', $marker)->delete();
        });
        echo "Synthetic profiles and programme removed. Temporary Education login disabled.\n";
        exit;
    }

    if (! hash_equals(getenv('PROFILE_QA_HASH') ?: '', hash_file('sha256', 'resources/js/components/leads/LeadOverviewStrips.jsx'))) {
        throw new RuntimeException('Staging controller mismatch');
    }

    if ($mode === 'verify') {
        $student = Lead::where('email', $addresses[0])->where('is_student', true)->firstOrFail();
        $programme = Program::where('slug', $marker)->where('status', 'draft')->firstOrFail();
        if ($student->proposed_program_ids !== [$programme->id] || $student->proposals()->exists()
            || MessageLog::whereIn('recipient_type', ['lead', Lead::class])->where('recipient_id', $student->id)->exists()) {
            throw new RuntimeException('Shortlist persistence or side-effect assertion failed');
        }
        echo "Shortlist saved the expected programme, without a proposal version or message.\n";
        exit;
    }

    if ($mode !== 'setup' || User::withTrashed()->where('email', $email)->exists()
        || Lead::withTrashed()->whereIn('email', $addresses)->exists() || Program::where('slug', $marker)->exists()) {
        throw new RuntimeException('Fresh staging fixture required');
    }

    $password = Str::random(56);
    $contact = now('Pacific/Auckland')->startOfDay()->subDays(7);
    $date = $contact->format('j M Y');
    $ids = DB::transaction(function () use ($email, $password, $addresses, $marker, $phone, $title, $contact) {
        $user = User::withoutEvents(fn () => User::create([
            'name' => 'Education Profile QA', 'email' => $email, 'password' => $password,
            'role' => 'education', 'is_active' => true,
        ]));
        $school = School::withoutEvents(fn () => School::create(['name' => $marker, 'slug' => $marker]));
        $programme = Program::withoutEvents(fn () => Program::create([
            'title' => $title, 'slug' => $marker, 'level' => 7, 'school_id' => $school->id,
            'category' => 'bachelors', 'status' => 'draft',
        ]));
        $student = Lead::withoutEvents(fn () => Lead::create([
            'first_name' => 'Profile QA', 'last_name' => 'Student', 'email' => $addresses[0],
            'phone' => $phone, 'residence_city' => 'Lower Hutt', 'residence_country' => 'New Zealand',
            'status' => 'Contact Attempted', 'is_student' => true, 'education_stage' => 'Pre-Screening Done',
        ]));
        SchoolWorkspaceRecord::create([
            'kind' => 'enrolment', 'lead_id' => $student->id, 'school_id' => $school->id,
            'program_id' => $programme->id,
            'data' => ['status' => 'Enrolled', 'intake' => 'January 2027', 'ends_on' => '2027-05-08'],
        ]);
        $pipeline = Lead::withoutEvents(fn () => Lead::create([
            'first_name' => 'Profile QA', 'last_name' => 'Pipeline', 'email' => $addresses[1], 'status' => 'New Leads',
        ]));
        foreach ([
            ['Contact Attempted', ['status' => ['old' => 'New Leads', 'new' => 'Contact Attempted']], $contact->copy()->utc()],
            ['Updated phone', ['phone' => ['old' => null, 'new' => $phone]], now()->subHour()],
        ] as [$description, $changes, $time]) {
            $activity = new ActivityLog([
                'user_id' => $user->id, 'action' => 'lead.updated', 'description' => $description,
                'properties' => ['subject_type' => 'Lead', 'subject_id' => $student->id, 'changes' => $changes],
            ]);
            $activity->created_at = $time;
            $activity->save();
        }
        return ['student' => $student->id, 'pipeline' => $pipeline->id];
    });

    echo json_encode(compact('origin', 'email', 'password', 'addresses', 'name', 'phone', 'location', 'date', 'title', 'ids'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, "Staging profile fixture failed ($mode): ".$error::class."\n");
    exit(1);
}
