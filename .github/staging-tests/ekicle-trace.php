<?php
use App\Models\EmailCampaign;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
if (realpath(getcwd()) !== '/var/www/epathways-production') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (DB::connection()->getDatabaseName() !== 'epathways_production') exit(2);
$c = EmailCampaign::findOrFail(21);
if ($c->name !== 'Holiday Break Announcement 2026' || $c->total_recipients !== 1139) exit(3);
$logs = $c->logs()->get(['status','sent_at','provider_message_id','recipient_address']);
$ids = $logs->pluck('provider_message_id')->filter()->map(fn($id) => trim($id, '<>'))->flip();
$t = Mail::mailer()->getSymfonyTransport();
echo json_encode(['campaign'=>$c->id,'portal_states'=>$logs->countBy('status'),'transport_ids'=>$ids->count(),'first_transport'=>$logs->whereNotNull('sent_at')->min('sent_at'),'last_transport'=>$logs->max('sent_at'),'mailer'=>$t::class,'brevo'=>$t instanceof EsmtpTransport && preg_match('/brevo\.com|sendinblue\.com/i',$t->getStream()->getHost())])."\n";
$key = config('services.brevo.sms_key');
if (! $key) { echo "Provider API key is unavailable in application configuration.\n"; exit; }
try {
    $api = Http::withHeaders(['api-key'=>$key])->acceptJson()->baseUrl('https://api.brevo.com/v3')->timeout(20);
    $plan = $api->get('/account');
    echo json_encode(['account_http'=>$plan->status(),'plans'=>collect($plan->json('plan')??[])->pluck('type')->all()])."\n";
    $days = ['startDate'=>'2026-12-17','endDate'=>'2026-12-18'];
    $events = $api->get('/smtp/statistics/events',$days+['limit'=>5000]);
    $matching = collect($events->json('events')??[])->filter(fn($e)=>$ids->has(trim($e['messageId']??'','<>')));
    foreach ($logs->filter(fn($row)=>in_array(strtolower($row->recipient_address),['xyrken@gmail.com','kent.andrey.aguhob16@gmail.com'])) as $test) {
        $sub = $api->get('/smtp/statistics/events',$days+['email'=>$test->recipient_address,'limit'=>80]);
        echo json_encode(['test_http'=>$sub->status(),'test_matched_events'=>collect($sub->json('events')??[])->filter(fn($e)=>trim($e['messageId']??'','<>')===trim($test->provider_message_id??'','<>'))->countBy('event')])."\n";
    }
    echo json_encode(['events_http'=>$events->status(),'campaign_events'=>$matching->countBy('event'),'matched_message_ids'=>$matching->pluck('messageId')->unique()->count()])."\n";
} catch(Throwable $e) { echo 'Provider trace unavailable: '.$e::class."\n"; }
