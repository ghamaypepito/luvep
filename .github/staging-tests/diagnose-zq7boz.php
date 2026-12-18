<?php

use App\Models\AccommodationAgreement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

if (realpath(getcwd()) !== '/var/www/epathways-production') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (rtrim(config('app.url'), '/') !== 'https://luvep.com' || ! $app->environment('production')) exit(1);

$queue = config('queue.default');
$mail = config('mail.default');
$result = [
    'queue_driver' => config("queue.connections.$queue.driver"),
    'mail_transport' => config("mail.mailers.$mail.transport"),
    'route_available' => Route::has('agreement.sign.show'),
];
foreach (AccommodationAgreement::latest('id')->whereIn('status', ['sent', 'viewed'])->limit(12)->get()->merge(AccommodationAgreement::whereKey(17)->get())->unique('id') as $a) {
    $result['agreements'][] = [
        'id' => $a->id,
        'status' => $a->status,
        'archived' => (bool) $a->archived_at,
        'individual_signers' => $a->hasIndividualSigners(),
        'indexes' => $a->data['signer_indexes'] ?? [],
        'revision' => $a->data['revision'] ?? 1,
        'token_present' => (bool) $a->signing_token,
        'signing_host' => parse_url($a->signingUrl() ?? '', PHP_URL_HOST),
        'emails' => $a->emails()->where('kind', 'signing_link')->oldest('id')->limit(20)
            ->get(['id','status','created_at','sent_at'])->toArray(),
    ];
}
$recent = now()->subDays(2);
if (Schema::hasTable('jobs')) {
    $result['database_queue'] = DB::table('jobs')->select('queue', DB::raw('count(*) as count'), DB::raw('min(created_at) as oldest'))
        ->groupBy('queue')->get()->toArray();
    $result['pending_signing_jobs'] = DB::table('jobs')->where('payload','like','%AgreementSigningLink%')->count();
}
if (Schema::hasTable('failed_jobs')) {
    $result['recent_failed_job_count'] = DB::table('failed_jobs')->where('failed_at','>=',$recent)->count();
    foreach (DB::table('failed_jobs')->where('failed_at','>=',$recent)->where('payload','like','%AgreementSigningLink%')->latest('id')->limit(12)->get(['queue','exception','failed_at']) as $job) {
        $categories=[];
        foreach (['TransportException','MaxAttemptsExceededException','SQLSTATE','Connection refused','timed out','Authentication','SMTP','Could not open','after mail','Deadlock','Expected response code','Serialization'] as $category) {
            if (stripos($job->exception,$category)!==false) $categories[]=$category;
        }
        $result['recent_failed_signing_jobs'][]=['at'=>$job->failed_at,'queue'=>$job->queue,'categories'=>$categories];
    }
}

$key = config('services.brevo.sms_key');
$result['brevo_key_configured'] = is_string($key) && $key !== '';
if ($result['brevo_key_configured']) {
    $from = '2026-12-17';
    $to = '2026-12-18';
    $reader = Illuminate\Support\Facades\Http::withHeaders(['api-key' => $key])->acceptJson()->timeout(12);
    $account = $reader->get('https://api.brevo.com/v3/account');
    $result['provider_account'] = ['http'=>$account->status(),'relay_enabled'=>$account->json('relay.enabled'),
        'email_plan'=>collect($account->json('plan', []))->reject(fn ($plan) => ($plan['type'] ?? null) === 'sms')->map(fn ($plan) => \Illuminate\Support\Arr::only($plan,['type','credits','creditsType']))->values()->all(),
        'smtp_account_matches'=>is_string($account->json('relay.data.userName')) && strcasecmp($account->json('relay.data.userName'), (string) config('mail.mailers.smtp.username'))===0];
    foreach ([17,18,19] as $id) {
        $a = AccommodationAgreement::find($id);
        if (! $a) continue;
        foreach ($a->data['signer_indexes'] ?? [] as $index) {
            $address = $a->data['subtenants'][$index]['email'] ?? null;
            if (! filter_var($address, FILTER_VALIDATE_EMAIL)) continue;
            try {
                $query = ['email'=>$address,'startDate'=>$from,'endDate'=>$to,'limit'=>100];
                $messages = $reader->get('https://api.brevo.com/v3/smtp/emails',$query);
                $events = $reader->get('https://api.brevo.com/v3/smtp/statistics/events',$query);
                $match = collect($messages->json('transactionalEmails', []))->where('subject','Your Exalt tenancy agreement — ready to sign')->keyBy('messageId');
                $counts = collect($events->json('events', []))->filter(fn ($event) => $match->has($event['messageId'] ?? ''))->countBy('event')->all();
                $classes = [];
                foreach ($events->json('events', []) as $event) {
                    if (! $match->has($event['messageId'] ?? '') || ! in_array($event['event'] ?? '', ['error','blocked','hardBounce','softBounce','deferred','invalid_email'], true)) continue;
                    foreach (['credit','quota','limit','blocked','suspend','authentication','blacklist','invalid','bounce','policy','mailbox','throttle'] as $category) {
                        if (stripos((string) ($event['reason'] ?? ''),$category)!==false) $classes[]=$category;
                    }
                }
                $result['brevo'][] = ['agreement'=>$id,'signer'=>$index,'all_recent_events'=>count($events->json('events', [])),'reason_categories'=>array_values(array_unique($classes)),'domain'=>str_contains($address,'@gmail.com')?'gmail':'other',
                    'messages_status'=>$messages->status(),'events_status'=>$events->status(),'provider_code'=>$messages->json('code'),'matching_messages'=>$match->count(),'events'=>$counts];
            } catch (Throwable $exception) {
                $result['brevo'][] = ['agreement'=>$id,'signer'=>$index,'error_type'=>$exception::class];
            }
        }
    }
}
echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
