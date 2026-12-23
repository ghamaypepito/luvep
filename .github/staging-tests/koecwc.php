<?php

use App\Mail\TemplatedMessage;
use App\Models\MessageTemplate;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$origin = 'https://staging.epathways.co.nz';
$run = getenv('QA_RUN');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || !preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);

$email = "qa-koecwc-{$run}@example.test";
$key = 'qa_koecwc_'.$run;
try {
    if (getenv('QA_MODE') === 'cleanup') {
        MessageTemplate::where('key', $key)->delete();
        $admin = User::where('email', $email)->first();
        if ($admin) {
            $admin->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(64)])->saveQuietly();
            DB::table('sessions')->where('user_id', $admin->id)->delete();
        }
        echo '{}';
        exit;
    }

    if (getenv('QA_MODE') === 'inspect') {
        $template = MessageTemplate::where('key', $key)->firstOrFail();
        $message = new TemplatedMessage($template->email_subject, $template->email_body, [], branding: $template->branding);
        $html = $message->render();
        echo json_encode([
            'branding' => $template->branding,
            'body' => str_contains($html, 'Synthetic email template check'),
            'banner' => str_contains($html, 'alt="EP" width="600"'),
            'cta' => str_contains($html, 'Book your free consultation with EP'),
        ], JSON_THROW_ON_ERROR);
        exit;
    }

    if (getenv('QA_MODE') !== 'setup' || !hash_equals((string) getenv('QA_HASH'), hash_file('sha256','app/Models/EmailBranding.php'))) {
        throw new RuntimeException('Wrong staging revision');
    }

    $password = Str::random(48);
    $templateId = DB::transaction(function () use ($email,$password,$key) {
        User::withoutEvents(fn () => User::create([
            'name' => 'Email Template QA', 'email' => $email, 'password' => $password, 'role' => 'super_admin', 'is_active' => true,
        ]));
        return MessageTemplate::create([
            'key' => $key, 'name' => 'No branding QA template', 'department' => 'education', 'branding' => 'education',
            'channels' => ['email'], 'email_subject' => 'QA template preview', 'email_body' => '<p>Synthetic email template check</p>',
            'is_active' => false,
        ])->id;
    });
    echo json_encode(compact('email','password','templateId'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging fixture failed ('.$error::class.').'.PHP_EOL);
    exit(1);
}
