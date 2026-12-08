<?php

use App\Models\{EmailReply, Lead, LeadNote, MessageLog, Program, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('CONTACT_QA_RUN');
$mode = getenv('CONTACT_QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}

$marker = 'qa-avjhfs-'.$run;
$email = $marker.'-staff@example.test';
$cases = [
    ['green', 'Today', 0, 'sent', 'bg-emerald-50'],
    ['light-orange', 'One week', 7, 'inbound', 'bg-orange-50'],
    ['orange', 'Two weeks', 14, 'legacy', 'bg-orange-200'],
    ['light-red', 'Three weeks', 21, 'note', 'bg-red-50'],
    ['red', 'Four weeks', 28, 'sent', 'bg-red-200'],
    ['empty', 'No contact', null, 'none', null],
];
$addresses = array_map(fn ($case) => $marker.'-'.$case[0].'@example.test', $cases);
$shortlist = 'Graduate Diploma in Teaching (Secondary)';

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($email, $addresses, $marker) {
            if ($staff = User::where('role', 'education')->where('email', $email)->first()) {
                $staff->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $staff->id)->delete();
            }
            $students = Lead::whereIn('email', $addresses)->where('last_name', 'QA Student')->get();
            $ids = $students->pluck('id');
            MessageLog::whereIn('recipient_id', $ids)->whereIn('recipient_type', ['lead', Lead::class])
                ->whereIn('recipient_address', $addresses)->delete();
            EmailReply::whereIn('lead_id', $ids)->whereIn('from_email', $addresses)->delete();
            LeadNote::whereIn('lead_id', $ids)->whereIn('body', ['Synthetic client call', 'Synthetic internal progress update'])->delete();
            foreach ($students as $student) {
                $student->updateQuietly(['proposed_program_ids' => null]);
                Lead::withoutEvents(fn () => $student->delete());
            }
            Program::where('slug', $marker.'-programme')->where('status', 'draft')->delete();
        });
        echo "Archived synthetic students, cleared synthetic contact records, and disabled temporary staff access.\n";
        exit;
    }

    if ($mode !== 'setup' || ! hash_equals(getenv('CONTACT_QA_HASH') ?: '',
        hash_file('sha256', 'resources/js/components/leads/LeadOverviewStrips.jsx'))
        || User::withTrashed()->where('email', $email)->exists()
        || Lead::withTrashed()->whereIn('email', $addresses)->exists()
        || Program::where('slug', $marker.'-programme')->exists()) {
        throw new RuntimeException('Expected staging build and fresh fixture required');
    }

    $password = Str::random(56);
    $rows = DB::transaction(function () use ($email, $password, $addresses, $marker, $cases, $shortlist) {
        $staff = User::withoutEvents(fn () => User::create([
            'name' => 'Education Staging QA', 'email' => $email, 'password' => $password,
            'role' => 'education', 'is_active' => true,
        ]));
        $programme = Program::withoutEvents(fn () => Program::create([
            'title' => $shortlist, 'slug' => $marker.'-programme', 'level' => '7',
            'location' => 'Auckland', 'category' => 'bachelors', 'status' => 'draft',
        ]));
        $today = now('Pacific/Auckland')->startOfDay();
        $rows = [];
        foreach ($cases as $index => [$key, $name, $days, $source, $class]) {
            $address = $addresses[$index];
            $lead = Lead::withoutEvents(fn () => Lead::create([
                'first_name' => $name, 'last_name' => 'QA Student', 'email' => $address,
                'status' => 'New Leads', 'is_student' => true, 'student_converted_at' => now(),
                'education_stage' => 'School Enrolment', 'source' => 'staff',
                'proposed_program_ids' => $key === 'green' ? [$programme->id] : null,
            ]));
            $id = $lead->id;
            $at = $days === null ? null : $today->copy()->subDays($days);
            $utc = $at?->copy()->utc();
            $log = [
                'recipient_id' => $id, 'channel' => 'email', 'recipient_address' => $address,
                'subject' => 'Staging QA only', 'body' => 'Fixture only. No message was sent.',
            ];
            if ($source === 'sent' || $source === 'legacy') {
                MessageLog::create($log + [
                    'recipient_type' => $source === 'legacy' ? Lead::class : 'lead',
                    'status' => 'sent', 'sent_at' => $utc,
                ]);
            } elseif ($source === 'inbound') {
                EmailReply::create([
                    'lead_id' => $id, 'direction' => 'inbound', 'from_email' => $address,
                    'to_email' => $email, 'received_at' => $utc, 'subject' => 'Staging QA only',
                ]);
            } elseif ($source === 'note') {
                LeadNote::withoutEvents(fn () => $lead->notes()->make([
                    'kind' => 'client_contact', 'user_id' => $staff->id, 'body' => 'Synthetic client call',
                ])->forceFill(['created_at' => $utc])->save());
            }
            if ($key === 'red' || $key === 'empty') {
                MessageLog::create($log + ['recipient_type' => 'lead', 'status' => 'failed']);
                LeadNote::withoutEvents(fn () => $lead->notes()->create([
                    'kind' => 'general', 'user_id' => $staff->id, 'body' => 'Synthetic internal progress update',
                ]));
            }
            $name .= ' QA Student';
            $date = $at?->format('j M Y');
            $rows[] = compact('id', 'key', 'name', 'days', 'class', 'date');
        }

        return $rows;
    });

    echo json_encode(compact('origin', 'email', 'password', 'rows', 'shortlist'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, "Staging Last Contact fixture failed ($mode): ".$error::class."\n");
    exit(1);
}
