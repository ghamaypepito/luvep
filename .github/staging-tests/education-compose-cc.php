<?php

use App\Models\MessageLog;
use App\Models\User;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('STAGE_FIXTURE_RUN');
$mode = getenv('STAGE_FIXTURE_MODE');
if (rtrim((string) config('app.url'), '/') !== $origin || ! preg_match('/^\d+-\d+$/', $run ?: '')) {
    fwrite(STDERR, "Staging fixture environment could not be verified.\n");
    exit(1);
}

$email = "qa-7qqzvl-{$run}@example.test";
$subject = "[STAGING TEST] Education Compose CC — TKT-7QQZVL ({$run})";
$actor = fn () => User::where('email', $email);

try {
    if ($mode === 'setup') {
        $transport = config('mail.mailers.'.config('mail.default').'.transport');
        if (! in_array($transport, ['smtp', 'sendmail', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun'], true)) {
            fwrite(STDERR, "Staging outbound mail is unavailable. No test account or email was created.\n");
            exit(1);
        }
        if ($actor()->withTrashed()->exists() || MessageLog::where('subject', $subject)->exists()) {
            throw new RuntimeException('This run already created a fixture.');
        }
        $password = Str::random(48);
        User::createQuietly(['name' => 'Staging QA Education', 'email' => $email,
            'password' => $password, 'role' => 'education', 'is_active' => true]);
        echo json_encode(compact('origin', 'email', 'password', 'subject'), JSON_THROW_ON_ERROR);
    } elseif ($mode === 'verify') {
        $user = $actor()->sole();
        $sent = MessageLog::where('triggered_by_user_id', $user->id);
        for ($attempt = 0; $attempt < 24; $attempt++) {
            $rows = $sent->get();
            if ($rows->count() > 1) {
                throw new RuntimeException('The staging account logged more than one email.');
            }
            $log = $rows->first();
            if ($log?->subject === $subject && $log->status === MessageLog::STATUS_SENT && $log->sent_at) {
                echo "Exactly one staging message was accepted by the outbound mail transport.\n";
                exit(0);
            }
            if ($log?->status === MessageLog::STATUS_FAILED) {
                fwrite(STDERR, "One staging message failed at the mail service.\n");
                exit(1);
            }
            sleep(2);
        }
        fwrite(STDERR, $log ? "One staging message exists, but mail acceptance was not observed.\n" : "No staging message was logged.\n");
        exit(1);
    } elseif ($mode === 'cleanup') {
        $actor()->first()?->forceFill([
            'is_active' => false, 'remember_token' => null, 'password' => Str::random(56),
        ])->saveQuietly();
        echo "Disabled the temporary Education staff account.\n";
    } else {
        exit(1);
    }
} catch (Throwable $error) {
    fwrite(STDERR, "Staging mail fixture {$mode} failed (".get_class($error).").\n");
    exit(1);
}
