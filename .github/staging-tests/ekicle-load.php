<?php
use App\Jobs\SendCampaign;
use App\Models\EmailCampaign;
use App\Models\Lead;
use App\Models\MessageTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

function check(bool $valid, string $label): void {
    if (! $valid) throw new RuntimeException($label);
}

try {
    check(realpath(getcwd()) === '/var/www/epathways-staging', 'Unexpected host directory');
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    check(rtrim(config('app.url'), '/') === 'https://staging.epathways.co.nz' && DB::connection()->getDatabaseName() === 'epathways_staging', 'Unexpected application or database');
    check(hash_equals((string) getenv('QA_JOB'), hash_file('sha256', 'app/Jobs/SendCampaign.php')), 'Unexpected deployed job revision');
    $port = filter_var(getenv('QA_PORT'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1024,'max_range'=>65535]]);
    check($port !== false, 'Invalid loopback port');
    $queueName = 'ekicle-qa-'.Str::lower(Str::random(14));
    config([
        'mail.default' => 'ekicle-local',
        'mail.mailers.ekicle-local' => ['transport'=>'smtp','scheme'=>'smtp','host'=>'127.0.0.1','port'=>$port,'timeout'=>8],
        'queue.default'=>'database',
        'queue.connections.database.queue'=>$queueName,
        'queue.connections.database.connection'=>config('database.default'),
        'queue.connections.database.after_commit'=>false,
    ]);
    DB::beginTransaction();
    try {
        $fixture = Str::lower(Str::random(12));
        $total = 1001;
        $rows = [];
        for ($i=0; $i<$total; $i++) {
            $rows[] = [
                'lead_id' => 'QA-EKICLE-'.Str::upper(Str::random(12)),
                'first_name' => 'Bulk QA', 'last_name' => (string) $i, 'source' => 'manual',
                'email' => "ekicle-{$fixture}-{$i}@example.test", 'stage'=>'Qualified',
                'created_at'=>now(), 'updated_at'=>now(),
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) Lead::query()->insert($chunk);
        $leadIds = Lead::query()->where('email','like',"ekicle-{$fixture}-%@example.test")->pluck('id')->all();
        check(count($leadIds)===$total, 'Synthetic recipient creation mismatch');
        $template = MessageTemplate::create([
            'name'=>'Bulk delivery QA', 'department'=>'', 'key'=>'qa-ekicle-'.$fixture,
            'channels'=>['email'], 'is_active'=>true, 'email_subject'=>'EKICLE synthetic load test',
            'email_body'=>'Isolated staging test for {{first_name}}.',
            'from_email'=>'sender@example.test','from_name'=>'Staging QA',
            'reply_to_email'=>'reply@example.test','reply_to_name'=>'QA Replies',
        ]);
        $campaign = EmailCampaign::create([
            'name'=>'EKICLE isolated load test','department'=>'','template_id'=>$template->id,
            'channel'=>'email','subject'=>$template->email_subject,'body'=>$template->email_body,
            'status'=>'sending','total_recipients'=>$total,'recipient_lead_ids'=>$leadIds,
        ]);
        $queue = Queue::connection('database');
        $job = new SendCampaign($campaign->id);
        // Seed the first queued recipient and put the campaign back in progress, as on a fan-out retry.
        $job->handle(app(\App\Services\CommunicationService::class));
        check($queue->size($queueName)===$total, 'Fan-out did not enqueue every selected recipient');
        $campaign->update(['status'=>'sending']);
        $job->handle(app(\App\Services\CommunicationService::class));
        check($queue->size($queueName)===$total && $campaign->logs()->count()===$total, 'Fan-out replay duplicated messages');
        $before = EmailCampaign::query()->withRecipientOutcomes()->findOrFail($campaign->id);
        check((int)$before->accepted_recipients===0 && $campaign->logs()->where('status','queued')->count()===$total,
            'Queued messages were counted as accepted');
        $processed = 0;
        while ($entry = $queue->pop($queueName)) {
            $entry->fire();
            if (! $entry->isDeletedOrReleased()) $entry->delete();
            $processed++;
        }
        $after = EmailCampaign::query()->withRecipientOutcomes()->findOrFail($campaign->id);
        check($processed===$total && (int)$after->accepted_recipients===$total && (int)$after->delivered_recipients===0,
            'SMTP acceptance and delivery were not distinguished');
        echo json_encode(['synthetic_recipients'=>$total,'queued_before_worker'=>$total,'jobs_processed'=>$processed,
            'accepted_by_relay'=>(int)$after->accepted_recipients,'provider_deliveries_claimed'=>0,'duplicate_jobs_after_replay'=>0]);
    } finally {
        DB::rollBack();
    }
} catch(Throwable $e) {
    fwrite(STDERR,'EKICLE staging failed at line '.$e->getLine().': '.$e::class.($e instanceof RuntimeException && $e::class===RuntimeException::class?' '.$e->getMessage():'')."\n");
    exit(1);
}
