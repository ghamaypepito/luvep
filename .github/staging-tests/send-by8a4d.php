<?php

use App\Http\Controllers\LeadDocumentController;
use App\Mail\DocumentReadyNotification;
use App\Mail\TemplatedMessage;
use App\Models\Lead;
use App\Models\Program;
use App\Models\School;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

$origin = 'https://staging.epathways.co.nz';
$recipient = getenv('QA_RECIPIENT');
$run = getenv('QA_RUN');
if (realpath(getcwd()) !== '/var/www/epathways-staging'
    || !preg_match('/^\d+-\d+$/D', $run ?: '')
    || !filter_var($recipient, FILTER_VALIDATE_EMAIL)
    || !str_ends_with(strtolower($recipient), '@gmail.com')) {
    exit(1);
}

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$phase = 'staging guards';
try {
    if (rtrim(config('app.url'), '/') !== $origin
        || DB::connection()->getDatabaseName() !== 'epathways_staging'
        || !Program::schoolOfferingDetailsInstalled()) {
        throw new RuntimeException();
    }

    $phase = 'test records';
    $names = ['Otago Polytechnic', 'Future Skills Academy', 'Auckland University of Technology (AUT)'];
    $lead = DB::transaction(function () use ($names, $run) {
        $schools = collect($names)->map(function (string $name) {
            return School::where('name', $name)->first()
                ?? School::firstOrCreate(['name' => $name.' (staging QA)'], ['status' => 'inactive']);
        });
        $program = Program::create([
            'title' => 'Bachelor of Construction (Quantity Surveying) [Staging QA '.$run.']',
            'level' => 7, 'category' => 'bachelors', 'status' => 'published',
            'school_id' => $schools[0]->id, 'tuition_fee' => 26900, 'intake_months' => 'February, July',
            'location' => 'Dunedin QA', 'specialization' => 'Blueprinting QA',
        ]);
        $program->additionalSchools()->attach($schools[1]->id, [
            'position' => 0, 'tuition_fee' => 24890, 'intake_months' => 'April, October',
            'location' => 'South Campus QA', 'specialization' => 'Building Methods QA',
        ]);
        $program->additionalSchools()->attach($schools[2]->id, [
            'position' => 1, 'tuition_fee' => 49860, 'intake_months' => 'September',
            'location' => 'City Campus QA', 'specialization' => null,
        ]);

        return Lead::withoutEvents(fn () => Lead::create([
            'first_name' => 'Staging', 'last_name' => 'Proposal QA',
            'email' => 'qa-by8a4d-mail-'.$run.'@example.test', 'tracking_code' => Str::upper(Str::random(16)),
            'status' => 'Proposal Sent', 'proposed_program_ids' => [$program->id],
            'proposal_review' => ['status' => 'approved', 'approved_at' => now()->toIso8601String()],
        ]));
    });

    $phase = 'rendering proposal notification';
    $lead->email = $recipient;
    $manager = Mail::getFacadeRoot();
    $smtp = config('mail.mailers.'.config('mail.default'), []);
    $host = strtolower((string) (parse_url((string) ($smtp['url'] ?? ''), PHP_URL_HOST) ?: ($smtp['host'] ?? '')));
    if (($smtp['transport'] ?? null) !== 'smtp' || in_array($host, ['', 'localhost', '127.0.0.1', '::1'], true)) {
        throw new RuntimeException();
    }
    $mailer = $manager->mailer();
    Bus::fake();
    Mail::fake();
    app(LeadDocumentController::class)->sendProposalReadyEmail($lead);
    $mail = Mail::queued(TemplatedMessage::class)->first() ?? Mail::queued(DocumentReadyNotification::class)->first();
    if (! $mail || ! $mail->hasTo($recipient)) {
        throw new RuntimeException();
    }
    $mail->to = [];
    $mail->to($recipient);
    $mail->cc = [];
    $mail->bcc = [];
    if ($mail instanceof TemplatedMessage) {
        $mail->ccList = null;
        $mail->bccList = null;
        $mail->subjectLine = '[Staging test] '.$mail->subjectLine;
    }
    if ($mail->attachments() !== []) {
        throw new RuntimeException();
    }
    $html = $mail->render();
    foreach ([...$names, $origin.'/track/'.$lead->tracking_code] as $text) {
        if (! str_contains($html, e($text))) {
            throw new RuntimeException();
        }
    }

    $phase = 'outbound provider';
    Mail::swap($manager);
    if (! $mailer->sendNow($mail)) {
        throw new RuntimeException();
    }
    echo "Provider accepted one staging proposal. The staged client tracker remains available.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging proposal stopped during '.$phase.' ('.$error::class.').'.PHP_EOL);
    exit(1);
}
