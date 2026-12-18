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
echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
