<?php
use App\Models\EmailCampaign;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

if (realpath(getcwd()) !== '/var/www/epathways-production') exit(1);
$deployment = json_decode(file_get_contents('.deployment-source.json'), true);
if (($deployment['commit'] ?? null) !== '3ad3488c8c41e96ceea8c756533376cc82e7370d') exit(2);
if (!hash_equals(getenv('EKICLE_SYNC_SHA'), hash_file('sha256', 'app/Console/Commands/SyncBulkMailDelivery.php'))) exit(3);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (DB::connection()->getDatabaseName() !== 'epathways_production') exit(4);
$campaign = EmailCampaign::findOrFail(21);
if ($campaign->name !== 'Holiday Break Announcement 2026' || (int) $campaign->total_recipients !== 1139) exit(5);
$counts = fn () => $campaign->logs()->get(['status'])->countBy('status');
$transport = Mail::mailer()->getSymfonyTransport();
$matches = $transport instanceof EsmtpTransport
    && in_array(strtolower($transport->getStream()->getHost()), ['smtp-relay.brevo.com','smtp-relay.sendinblue.com'], true);
echo json_encode(['before' => $counts(),'configured_brevo_transport' => $matches,
    'configured_provider_key' => (bool) config('services.brevo.sms_key')])."\n";
$exit = Artisan::call('campaigns:sync-email-delivery');
echo Artisan::output();
echo json_encode(['sync_exit'=>$exit, 'after' => $counts()])."\n";
exit($exit);
