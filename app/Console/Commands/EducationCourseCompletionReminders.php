<?php

namespace App\Console\Commands;

use App\Mail\TemplatedMessage;
use App\Models\Lead;
use App\Models\Program;
use App\Models\School;
use App\Models\SchoolWorkspaceRecord;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Throwable;

class EducationCourseCompletionReminders extends Command
{
    protected $signature = 'education:course-completion-reminders';

    protected $description = 'Email designated staff about upcoming Education programme completions';

    private const DELIVERIES = 'education_course_completion_reminders';

    public function handle(): int
    {
        if (! config('education.course_completion_reminders.enabled')) {
            return self::SUCCESS;
        }

        if (! Schema::hasTable(self::DELIVERIES)) {
            $this->error('Apply the course completion reminders migration first.');

            return self::FAILURE;
        }

        $recipients = array_unique(config('education.course_completion_reminders.recipients'));
        $today = CarbonImmutable::today('Pacific/Auckland');
        $students = Lead::where('is_student', true)->where('education_stage', 'Started Course');
        $failed = false;
        $sent = 0;

        $enrolments = SchoolWorkspaceRecord::where('kind', 'enrolment')
            ->whereIn('lead_id', (clone $students)->select('id'))
            ->whereIn('data->status', ['Enrolled', 'Currently Studying'])
            ->where('data->ends_on', '>', $today->toDateString())
            ->where('data->ends_on', '<=', $today->addDays(31)->toDateString())
            ->lazyById();

        foreach ($enrolments as $enrolment) {
            $endsOn = $enrolment->data['ends_on'];
            if (! is_string($endsOn) || ! CarbonImmutable::canBeCreatedFromFormat($endsOn, 'Y-m-d')) {
                continue;
            }

            $end = CarbonImmutable::createFromFormat('!Y-m-d', $endsOn, 'Pacific/Auckland');
            if ($end->toDateString() !== $endsOn || $today->lt($end->subMonthNoOverflow())) {
                continue;
            }

            $student = (clone $students)->find($enrolment->lead_id);
            if (! $student) {
                continue;
            }

            $name = e(trim($student->first_name.' '.$student->last_name));
            $programme = e(Program::find($enrolment->program_id)?->title ?? 'Programme details in the student profile');
            $school = e(School::find($enrolment->school_id)?->name ?? '');
            $date = $end->format('j F Y');
            $url = e(url("/portal/education/leads/{$student->id}?nav=students"));
            $body = "<p>{$name} is due to finish their programme on <strong>{$date}</strong> (New Zealand time).</p>"
                ."<p><strong>Programme:</strong> {$programme}<br><strong>School:</strong> {$school}</p>"
                ."<p><a href=\"{$url}\">Open student profile</a></p>";

            foreach ($recipients as $recipient) {
                $key = ['enrolment_id' => $enrolment->id, 'ends_on' => $endsOn, 'recipient' => $recipient];
                // Claim before contacting the transport so repeated runs cannot send a second copy.
                if (! DB::table(self::DELIVERIES)->insertOrIgnore($key + ['claimed_at' => now()])) {
                    continue;
                }

                try {
                    Mail::to($recipient)->sendNow(new TemplatedMessage('Education programme completion reminder', $body));
                } catch (Throwable $error) {
                    DB::table(self::DELIVERIES)->where($key)->update(['failed_at' => now()]);
                    report($error);
                    $failed = true;

                    continue;
                }

                DB::table(self::DELIVERIES)->where($key)->update(['sent_at' => now()]);
                $sent++;
            }
        }

        $this->info("Course completion reminders sent: {$sent}.");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}