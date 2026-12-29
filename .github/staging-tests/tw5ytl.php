<?php

use App\Mail\OnboardingStageEmail;
use App\Models\{AccommodationEmailMessage, ActivityLog, EoiSubmission, User};
use App\Services\Accommodation\RecordCommunications;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
$origin = 'https://staging.epathways.co.nz';
if (realpath(getcwd()) !== '/var/www/epathways-staging' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('app.url') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging') exit(1);

$staffEmail = "qa-tw5ytl-janille-{$run}@example.test";
$address = "qa-tw5ytl-household-{$run}@example.test";
if ($mode === 'cleanup') {
    AccommodationEmailMessage::where('address', $address)->delete();
    EoiSubmission::withTrashed()->where('email', $address)->get()->each(fn ($record) => $record->forceDeleteQuietly());
    User::where('email', $staffEmail)->get()->each(function ($user) {
        $user->notifications()->delete();
        DB::table('sessions')->where('user_id', $user->id)->delete();
        ActivityLog::where('user_id', $user->id)->delete();
        $user->forceDeleteQuietly();
    });
    exit;
}

if ($mode !== 'setup' || ! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Services/Accommodation/RecordCommunications.php'))) {
    throw new RuntimeException('Wrong staging revision.');
}

$password = Str::random(64);
$staff = User::withoutEvents(fn () => User::create([
    'name' => 'Janille QA', 'email' => $staffEmail, 'password' => $password, 'role' => 'accommodation', 'is_active' => true,
]));
config(['accommodation_onboarding.owners.Janille' => $staffEmail]);
$records = [];
$mailer = (new MailManager($app))->mailer('array');
foreach (['Riley QA Example', 'Alex QA Example'] as $name) {
    $record = EoiSubmission::withoutEvents(fn () => EoiSubmission::create([
        'full_legal_name' => $name, 'email' => $address, 'status' => 'new', 'form_type' => 'hot',
        'public_token' => (string) Str::uuid(), 'mobile' => '000', 'id_number' => 'synthetic',
        'visa_status' => 'Work Visa', 'nationality' => 'Synthetic', 'preferred_name' => $name, 'age' => 30,
        'room_type_interest' => 'single', 'tenancy_start_date' => '2027-01-01', 'stay_duration' => '1 month',
        'occupants' => '1', 'occupant_ages' => '30', 'employment_status' => 'Employed', 'current_address' => 'Synthetic',
        'current_address_duration' => '1 year', 'living_situation' => 'Renting', 'reason_for_moving' => 'Synthetic',
        'drinks_alcohol' => 'No', 'work_hours' => 'Day', 'flatmate_description' => 'Synthetic', 'preferred_viewing_time' => 'Any',
    ]));
    $records[] = $record->id;
    (new OnboardingStageEmail('Viewing availability', 'Could you confirm your availability?', $record->id))->to($address)->send($mailer);
}

$service = app(RecordCommunications::class);
$outbound = AccommodationEmailMessage::where('direction', 'out')->where('record_id', $records[1])->where('record_type', 'enquiry')->sole();
$refresh = fn () => $service->receive("reply-{$run}@example.test", $address, $service->references('<'.$outbound->message_id.'>', ''),
    'Re: Viewing availability', 'Tuesday afternoon works for the viewing.', now());
if (! $refresh() || $refresh() || $staff->notifications()->count() !== 1) {
    throw new RuntimeException('Reply import or once-only notification did not match.');
}
$unlinked = AccommodationEmailMessage::create(['direction' => 'out', 'message_id' => "unlinked-{$run}@accommodation.luvep.com",
    'address' => $address, 'occurred_at' => now()]);
if (! $service->receive("unmatched-{$run}@example.test", $address, [$unlinked->message_id], 'Needs staff review', 'Please check which record this belongs to.', now())) {
    throw new RuntimeException('Unmatched reply was not routed to review.');
}
echo json_encode(compact('origin', 'staffEmail', 'password', 'records'), JSON_THROW_ON_ERROR);
