<?php

use App\Models\EmailAutomationMessage;
use App\Models\Lead;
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
    fwrite(STDERR, "Staging fixture environment could not be verified.\n");
    exit(1);
}

$reference = "STAGING-QA-73B5SE-{$run}";
$actors = ['education' => "qa-73b5se-education-{$run}@example.test", 'immigration_manager' => "qa-73b5se-immigration-{$run}@example.test"];
$leadQuery = fn () => Lead::where('first_name', 'Staging QA 73B5SE')->where('last_name', $reference);
$newLeadQuery = fn () => Lead::where('first_name', 'Staging QA Follow-up')->where('last_name', $reference);
$olderNote = "Older Education note for {$run}.\nFull second line for the shared timeline.";
$newNote = "New Education note for {$run}.\nThe student has started their course.";

try {
    if ($mode === 'setup') {
        $events = EmailAutomationMessage::where('enabled', true)->whereNotNull('template_key')->whereIn('event_key', [
            'immigration.education.handoff', 'immigration.stage.for_assessment', 'immigration.stage.endorsed',
        ])->pluck('event_key');
        if ($events->intersect(['immigration.stage.for_assessment', 'immigration.stage.endorsed'])->isNotEmpty()) {
            fwrite(STDERR, "An Immigration stage email is enabled. No fixture created.\n");
            exit(1);
        }
        $performHandoff = ! $events->contains('immigration.education.handoff');
        $fixture = DB::transaction(function () use ($actors, $leadQuery, $newLeadQuery, $reference, $performHandoff, $origin, $olderNote, $newNote) {
            if ($leadQuery()->exists() || $newLeadQuery()->exists() || User::withTrashed()->whereIn('email', $actors)->exists()) {
                throw new RuntimeException('Fixture already exists.');
            }
            $credentials = [];
            foreach ($actors as $role => $email) {
                $password = Str::random(48);
                $actor = User::create(['role' => $role, 'name' => 'Staging QA '.$role, 'email' => $email,
                    'password' => $password, 'is_active' => true]);
                $credentials[$role] = ['email' => $email, 'password' => $password, 'id' => $actor->id];
            }
            $lead = Lead::create([
                'first_name' => 'Staging QA 73B5SE', 'last_name' => $reference,
                'status' => 'Qualified', 'is_student' => true, 'is_immigration_case' => ! $performHandoff,
                'education_stage' => $performHandoff ? 'School Enrolment' : 'Endorsed to Immigration',
                'immigration_converted_at' => $performHandoff ? null : now(),
                'immigration_converted_by' => $performHandoff ? null : $credentials['education']['id'],
            ]);
            $lead->notes()->create(['user_id' => $credentials['education']['id'],
                'author_name' => 'Staging QA education', 'author_role' => 'education', 'kind' => 'general',
                'body' => $olderNote]);
            $pipelineLead = Lead::create(['first_name' => 'Staging QA Follow-up', 'last_name' => $reference, 'status' => 'New Leads']);

            return ['leadId' => $lead->id, 'reference' => $reference, 'origin' => $origin,
                'pipelineLeadId' => $pipelineLead->id, 'olderNote' => $olderNote, 'newNote' => $newNote,
                'actors' => $credentials, 'performHandoff' => $performHandoff];
        });
        echo json_encode($fixture, JSON_THROW_ON_ERROR);
    } elseif ($mode === 'verify') {
        $lead = $leadQuery()->sole();
        $staff = User::whereIn('email', $actors)->pluck('id', 'role');
        $saved = collect($lead->stage_history)->map(fn ($entry) => [
            $entry['department'], $entry['stage'], (int) $entry['by_id'],
        ])->values()->all();
        $expected = [
            ['immigration', 'For Assessment', $staff['immigration_manager']],
            ['education', 'Started Course', $staff['education']],
            ['immigration', 'Endorsed', $staff['immigration_manager']],
        ];
        if (count($saved) === 4) {
            array_unshift($expected, ['education', 'Endorsed to Immigration', $staff['education']]);
        }
        if (! $lead->is_student || ! $lead->is_immigration_case || ! $lead->immigration_converted_at
            || $lead->immigration_converted_by !== $staff['education'] || $lead->status !== 'Qualified'
            || $lead->education_stage !== 'Started Course' || $lead->immigration_stage !== 'Endorsed' || $saved !== $expected) {
            fwrite(STDERR, "Final stages, staff attribution or handoff metadata did not match.\n");
            exit(1);
        }
        echo "One record retained both independent stages, correct staff history and original handoff.\n";
        if ($lead->notes()->where('user_id', $staff['education'])->where('body', $newNote)->count() !== 1) {
            throw new RuntimeException('Education note was not saved once.');
        }
        $pipeline = $newLeadQuery()->sole();
        $activities = $pipeline->notes()->where('user_id', $staff['immigration_manager'])->orderBy('follow_up_day')->get();
        if ($activities->pluck('follow_up_day')->all() !== [1, 4, 7]
            || $activities->pluck('follow_up_activity')->all() !== ['contacted', 'follow_up', 'response']
            || $pipeline->notes()->count() !== 3) {
            throw new RuntimeException('Follow-ups did not save once per activity.');
        }
        echo "Education note and three Immigration follow-ups were each saved once.\n";
    } elseif ($mode === 'cleanup') {
        foreach (User::whereIn('email', $actors)->get() as $actor) {
            $actor->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
        }
        foreach ($leadQuery()->get()->concat($newLeadQuery()->get()) as $lead) {
            $lead->deleteQuietly();
        }
        echo "Both staging leads archived and temporary accounts disabled.\n";
    } else {
        exit(1);
    }
} catch (Throwable $error) {
    fwrite(STDERR, "Staging fixture {$mode} failed (".get_class($error).").\n");
    exit(1);
}
