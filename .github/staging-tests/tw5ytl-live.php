<?php

use App\Mail\{AccommodationMailIdentity, OnboardingStageEmail};
use App\Models\{AccommodationEmailMessage, EoiSubmission, User};
use App\Notifications\AccommodationClientReplied;
use App\Services\Accommodation\ViewingSchedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\{DB, Mail};
use Illuminate\Support\Str;

$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
if (realpath(getcwd()) !== '/var/www/epathways-production' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== 'https://luvep.com' || DB::connection()->getDatabaseName() !== 'epathways_production') exit(1);

$label = "TW5YTL production QA {$run}";
$address = 'support@luvep.com';
$records = EoiSubmission::withTrashed()->where('email', $address)
    ->whereIn('full_legal_name', ["{$label} target", "{$label} control"]);
$subject = "Viewing availability - {$label}";
$proof = "Synthetic Support mailbox reply for {$label}.";
$alerts = fn (array $ids) => DB::table('notifications')->where('type', AccommodationClientReplied::class)
    ->whereIn('data->link', array_map(fn ($id) => "/portal/accommodation/communications/enquiry/{$id}", $ids));

try {
    if (in_array($mode, ['diagnose', 'readiness'], true)) {
        $config = config('services.imap');
        if ($mode === 'readiness') {
            $replyTo = strcasecmp(AccommodationMailIdentity::replyAddress()->address, $address) === 0;
            $inbox = strcasecmp((string) $config['username'], $address) === 0;
            echo 'Reply-To uses Support: '.($replyTo ? 'yes' : 'no').PHP_EOL;
            echo 'IMAP username uses Support: '.($inbox ? 'yes' : 'no').PHP_EOL;
            if (! $replyTo || ! $inbox || empty($config['password'])) {
                throw new RuntimeException('Production is not yet configured to receive Accommodation replies through Support.');
            }
        }
        echo 'Monitored mailbox matches the configured Reply-To: '.(
            strcasecmp((string) $config['username'], AccommodationMailIdentity::replyAddress()->address) === 0 ? 'yes' : 'no'
        ).PHP_EOL;
        $client = (new \Webklex\PHPIMAP\ClientManager())->make([
            'host' => $config['host'], 'port' => $config['port'], 'encryption' => $config['encryption'],
            'validate_cert' => true, 'username' => $config['username'], 'password' => $config['password'],
            'protocol' => 'imap', 'timeout' => 25,
        ]);
        try {
            $client->connect();
        } catch (Throwable $error) {
            $details = '';
            for ($cause = $error; $cause; $cause = $cause->getPrevious()) {
                $details .= ' '.$cause->getMessage();
            }
            $reason = match (true) {
                (bool) preg_match('/authenticationfailed|invalid credentials|invalid login|login failed|authenticate failed/i', $details) => 'authentication rejected',
                (bool) preg_match('/application.specific password|app password/i', $details) => 'mailbox requires an app password',
                (bool) preg_match('/certificate|handshake|ssl operation/i', $details) => 'TLS setup rejected',
                (bool) preg_match('/timed out|timeout/i', $details) => 'connection timed out',
                default => 'server rejected the connection or login',
            };
            throw new RuntimeException("The monitored mailbox could not be opened: {$reason}.");
        }
        echo "Monitored mailbox authenticated.\n";
        if ($mode === 'readiness') exit;
        $messages = $client->getFolder($config['folder'] ?? 'INBOX')->query()->subject($subject)
            ->setFetchBody(false)->setFetchFlags(false)->leaveUnread()->limit(5)->get();
        $replies = $messages->filter(fn ($email) => (string) $email->getSubject() === "Re: {$subject}");
        echo 'Exact QA replies in monitored folder: '.$replies->count().PHP_EOL;
        foreach ($replies as $reply) {
            $parent = (string) ($reply->getInReplyTo() ?? '');
            echo 'Reply has the application thread identifier: '.(str_contains($parent, '@accommodation.luvep.com') ? 'yes' : 'no').PHP_EOL;
        }
        exit;
    }
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($records, $address, $subject, $alerts) {
            $items = $records->get();
            $ids = $items->modelKeys();
            $alerts($ids)->delete();
            AccommodationEmailMessage::where('address', $address)->where(function ($query) use ($ids, $subject) {
                $query->where(fn ($linked) => $linked->where('record_type', 'enquiry')->whereIn('record_id', $ids))
                    ->orWhere(fn ($review) => $review->whereNull('record_id')->whereIn('subject', [$subject, "Re: {$subject}"]));
            })->delete();
            $items->each(fn ($item) => $item->forceDeleteQuietly());
        });
        exit;
    }
    if (! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Services/Accommodation/RecordCommunications.php'))) {
        throw new RuntimeException('Production release differs from the verified merge.');
    }

    $janille = User::whereRaw('LOWER(email) = ?', [strtolower((string) config('accommodation_onboarding.owners.Janille'))])
        ->where('is_active', true)->first();
    if (! $janille || ! ViewingSchedule::staffCanManage($janille)) {
        throw new RuntimeException('The configured Janille account lacks active Accommodation access.');
    }

    if ($mode === 'setup') {
        $replyTo = strtolower(AccommodationMailIdentity::replyAddress()->address);
        if (! preg_match('/^[a-z0-9._+%-]+@(luvep\.com|epathways\.co\.nz|epathways\.ph|dimmigration\.co)$/D', $replyTo)) {
            throw new RuntimeException('Configured Reply-To is outside the organization’s mail domains.');
        }
        if (! config('services.imap.username') || ! config('services.imap.password')) {
            throw new RuntimeException('The production mailbox importer is missing IMAP configuration.');
        }
        echo "Test Reply-To: {$replyTo}\n";
        if ($records->exists()) throw new RuntimeException('Test records already exist.');
        $items = DB::transaction(fn () => collect(['target', 'control'])->map(fn ($kind) =>
            EoiSubmission::withoutEvents(fn () => EoiSubmission::create([
                'full_legal_name' => "{$label} {$kind}", 'email' => $address, 'status' => 'new', 'form_type' => 'hot',
                'public_token' => (string) Str::uuid(), 'mobile' => '000', 'id_number' => 'synthetic',
                'visa_status' => 'Work Visa', 'nationality' => 'Synthetic', 'preferred_name' => 'QA',
                'age' => 30, 'room_type_interest' => 'single', 'tenancy_start_date' => now()->addMonth()->toDateString(),
                'stay_duration' => '1 month', 'occupants' => '1', 'occupant_ages' => '30',
                'employment_status' => 'Employed', 'current_address' => 'Synthetic',
                'current_address_duration' => '1 year', 'living_situation' => 'Renting', 'reason_for_moving' => 'Synthetic',
                'drinks_alcohol' => 'No', 'work_hours' => 'Day', 'flatmate_description' => 'Synthetic', 'preferred_viewing_time' => 'Any',
            ]))));
        $target = $items->first();
        (new OnboardingStageEmail($subject, 'Synthetic production mailbox test. No action is needed from staff.', $target->id))
            ->to($address)->send(Mail::mailer());
        if (! AccommodationEmailMessage::where('record_type', 'enquiry')->where('record_id', $target->id)
            ->where('direction', 'out')->whereNotNull('occurred_at')->exists()) {
            throw new RuntimeException('Outbound test message was not tracked as sent.');
        }
        echo "{$subject}\n";
        exit;
    }

    if ($mode !== 'verify') throw new RuntimeException('Unexpected QA operation.');
    $items = $records->get();
    $target = $items->firstWhere('full_legal_name', "{$label} target");
    $control = $items->firstWhere('full_legal_name', "{$label} control");
    if (! $target || ! $control) throw new RuntimeException('The synthetic test enquiries are missing.');
    $targetMessages = AccommodationEmailMessage::where('record_type', 'enquiry')->where('record_id', $target->id);
    $replies = $targetMessages->where('direction', 'in')->get();
    if ($replies->isEmpty()) {
        if (AccommodationEmailMessage::where('address', $address)->where('direction', 'in')->whereNull('record_id')
            ->where('subject', "Re: {$subject}")->exists()) {
            throw new RuntimeException('The live reply reached staff review instead of the test enquiry.');
        }
        exit(2);
    }
    if ($replies->count() !== 1 || $replies->first()->address !== $address || ! str_contains($replies->first()->body, $proof)) {
        throw new RuntimeException('Expected exactly one real inbound reply with the known test text.');
    }
    if (AccommodationEmailMessage::where('record_type', 'enquiry')->where('record_id', $control->id)->where('direction', 'in')->exists()) {
        throw new RuntimeException('A reply appeared on the control enquiry.');
    }
    $notices = $alerts($items->modelKeys())->get(['notifiable_id', 'data']);
    if ($notices->count() !== 1 || (int) $notices->first()->notifiable_id !== $janille->id
        || json_decode($notices->first()->data, true)['link'] !== "/portal/accommodation/communications/enquiry/{$target->id}") {
        throw new RuntimeException('Janille did not get exactly one portal notification linked to the target enquiry.');
    }
    echo "Verified one live Support mailbox reply on test enquiry {$target->id}, none on control enquiry {$control->id}, and one linked portal notification for Janille.\n";
} catch (Throwable $error) {
    $safeMessage = $error::class === RuntimeException::class ? $error->getMessage() : $error::class.' at line '.$error->getLine();
    fwrite(STDERR, "Production verification failed: {$safeMessage}\n");
    exit(1);
}
