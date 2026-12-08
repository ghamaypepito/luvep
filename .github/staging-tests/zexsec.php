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
$marker = 'qa-zexsec-'.$run;
$email = $marker.'-staff@example.test';
$studentEmail = $marker.'-student@example.test';
$emptyEmail = $marker.'-empty@example.test';
$titles = ['Graduate Diploma in Teaching (Secondary)', 'Master of Applied Management', 'Graduate Diploma in Information Technology'];
$programSlugs = array_map(fn ($index) => $marker.'-program-'.$index, array_keys($titles));

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($email, $studentEmail, $emptyEmail, $programSlugs) {
            if ($staff = User::where('role', 'education')->where('email', $email)->first()) {
                $staff->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $staff->id)->delete();
            }
            $students = Lead::whereIn('email', [$studentEmail, $emptyEmail])->where('last_name', 'QA Student')->get();
            foreach ($students as $student) {
                $student->updateQuietly(['proposed_program_ids' => null]);
                Lead::withoutEvents(fn () => $student->delete());
            }
            Program::whereIn('slug', $programSlugs)->where('status', 'draft')->delete();
        });
        echo "Archived synthetic students, removed draft programmes, and disabled temporary staging staff access.\n";
        exit;
    }

    if ($mode !== 'setup' || ! hash_equals(getenv('SHORTLIST_QA_HASH') ?: '',
        hash_file('sha256', 'resources/js/components/leads/LeadOverviewStrips.jsx'))
        || User::withTrashed()->where('email', $email)->exists()
        || Lead::withTrashed()->whereIn('email', [$studentEmail, $emptyEmail])->exists()
        || Program::whereIn('slug', $programSlugs)->exists()) {
        throw new RuntimeException('Expected staging build and fresh fixture required');
    }
    $password = Str::random(56);
    [$studentId, $emptyId] = DB::transaction(function () use ($email, $password, $studentEmail, $emptyEmail, $titles, $programSlugs) {
        User::withoutEvents(fn () => User::create([
            'name' => 'Education Staging QA', 'email' => $email, 'password' => $password,
            'role' => 'education', 'is_active' => true,
        ]));
        $ids = [];
        foreach ($titles as $index => $title) {
            $ids[] = Program::withoutEvents(fn () => Program::create([
                'title' => $title, 'slug' => $programSlugs[$index], 'level' => '7',
                'location' => 'Auckland', 'category' => 'bachelors', 'status' => 'draft',
            ]))->id;
        }
        $create = fn ($firstName, $address, $shortlist) => Lead::withoutEvents(fn () => Lead::create([
            'first_name' => $firstName, 'last_name' => 'QA Student', 'email' => $address,
            'status' => 'New Leads', 'is_student' => true, 'student_converted_at' => now(),
            'education_stage' => 'School Enrolment', 'source' => 'staff',
            'student_school' => 'Example Enrolled School', 'proposed_program_ids' => $shortlist,
        ]))->id;
        return [
            $create('Shortlist', $studentEmail, [$ids[1], $ids[0], $ids[2]]),
            $create('Empty Shortlist', $emptyEmail, null),
        ];
    });
    $names = [$titles[1], $titles[0], $titles[2]];
    echo json_encode(compact('origin', 'email', 'password', 'studentId', 'emptyId', 'names'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, "Staging shortlist verification failed ($mode): ".$error::class."\n");
    exit(1);
}
