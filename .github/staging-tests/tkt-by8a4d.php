<?php

use App\Http\Controllers\LeadDocumentController;
use App\Mail\DocumentReadyNotification;
use App\Mail\TemplatedMessage;
use App\Models\Lead;
use App\Models\Program;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$origin = 'https://staging.epathways.co.nz';
$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || !preg_match('/^\d+-\d+$/D', $run ?: '') || !Program::schoolOfferingDetailsInstalled()) exit(1);

$email = 'qa-by8a4d-admin-'.$run.'@example.test';
$client = 'qa-by8a4d-client-'.$run.'@example.test';
$title = 'QA BY8A4D Construction '.$run;
$singleTitle = 'QA BY8A4D Single '.$run;
$schools = ['Otago Polytechnic', 'Future Skills Academy', 'Auckland University of Technology (AUT)'];
$admin = User::where('email', $email);

try {
    if ($mode === 'cleanup') {
        if ($user = $admin->first()) {
            $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            if ($lead = Lead::where('email', $client)->first()) {
                Lead::withoutEvents(fn () => $lead->forceDelete());
            }
            Program::withoutEvents(fn () => Program::whereIn('title', [$title, $singleTitle])->get()->each->delete());
        }
        School::withoutEvents(fn () => School::where('name', 'like', 'QA '.$run.' %')->get()->each->delete());
        echo "Synthetic staging programme and lead removed. Test login disabled.\n";
        exit;
    }

    if ($mode === 'setup') {
        $password = Str::random(48);
        User::withoutEvents(fn () => User::create([
            'name' => 'Education QA', 'email' => $email, 'password' => $password,
            'role' => 'super_admin', 'is_active' => true,
        ]));
        $catalogue = collect($schools)->map(function ($name) use ($run) {
            $prefix = str_replace(' (AUT)', '', $name);
            $matches = School::where('name', 'like', $prefix.'%')->orderBy('name')->get();
            $school = $matches->firstWhere('name', $name) ?? ($matches->count() === 1 ? $matches->first() : null);

            return $school ?? School::create(['name' => 'QA '.$run.' '.$name, 'status' => 'inactive']);
        });
        $schools = $catalogue->pluck('name')->all();
        $schoolIds = $catalogue->pluck('id')->all();
        echo json_encode(compact('origin', 'email', 'password', 'title', 'singleTitle', 'schools', 'schoolIds'), JSON_THROW_ON_ERROR);
        exit;
    }
    $admin->sole();
    $program = Program::where('title', $title)->sole();
    if ($mode === 'pending') {
        $single = Program::create([
            'title' => $singleTitle, 'level' => 7, 'category' => 'bachelors', 'status' => 'published',
            'school_id' => $program->school_id, 'intake_months' => 'June',
        ]);
        $lead = Lead::withoutEvents(fn () => Lead::create([
            'first_name' => 'Synthetic', 'last_name' => 'Programme QA '.$run,
            'email' => $client, 'tracking_code' => Str::upper(Str::random(14)), 'status' => 'Proposal Sent',
            'proposed_program_ids' => [$program->id, $single->id],
            'proposal_review' => ['status' => 'pending', 'submitted_at' => now()->toIso8601String()],
        ]));
        echo json_encode(['leadId' => $lead->id, 'trackingCode' => $lead->tracking_code, 'slug' => $program->slug], JSON_THROW_ON_ERROR);
        exit;
    }
    if ($mode === 'email') {
        $lead = Lead::where('email', $client)->sole();
        if ($lead->proposalStatus() !== 'approved') exit(1);
        Bus::fake();
        Mail::fake();
        app(LeadDocumentController::class)->sendProposalReadyEmail($lead);
        $mail = Mail::queued(TemplatedMessage::class)->first() ?? Mail::queued(DocumentReadyNotification::class)->first();
        if (! $mail || ! $mail->hasTo($client)) exit(1);
        $html = $mail->render();
        foreach ($program->schoolOptions()->pluck('name') as $school) {
            if (str_contains($html, e($school))) throw new RuntimeException('Unexpected school details in proposal email.');
        }
        if (! str_contains($html, $origin.'/track/'.$lead->tracking_code)) throw new RuntimeException('Proposal notification is missing its tracker link.');
        echo str_replace($lead->tracking_code, 'PRIVATE-QA-LINK', $html);
        exit;
    }
    exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, 'Programme staging fixture error in '.$mode.' ('.$error::class.') at '.basename($error->getFile()).':'.$error->getLine().".\n");
    if ($error instanceof RuntimeException) fwrite(STDERR, substr($error->getMessage(), 0, 180)."\n");
    exit(1);
}
