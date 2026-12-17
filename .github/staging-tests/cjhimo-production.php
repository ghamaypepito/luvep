<?php

use App\Http\Controllers\BulkEmailController;
use App\Jobs\SendCampaign;
use App\Models\EmailCampaign;
use App\Models\Lead;
use App\Models\MessageTemplate;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

try {
    $origin = 'https://luvep.com';
    check(realpath(getcwd()) === '/var/www/epathways-production', 'Unexpected production verification directory');
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

    $deployed = json_decode(file_get_contents('.deployment-source.json'), true, flags: JSON_THROW_ON_ERROR);
    check(($deployed['commit'] ?? null) === getenv('QA_COMMIT'), 'Unexpected production deployment');
    foreach (['QA_JOB' => 'app/Jobs/SendCampaign.php', 'QA_SERVICE' => 'app/Services/CommunicationService.php'] as $expected => $file) {
        check(hash_equals((string) getenv($expected), hash_file('sha256', $file)), 'Unexpected production verification revision');
    }
    check(rtrim(config('app.url'), '/') === $origin && DB::connection()->getDatabaseName() === 'epathways_production', 'Unexpected production verification application or database');

    $port = filter_var(getenv('QA_SMTP_PORT'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024, 'max_range' => 65535]]);
    check($port !== false, 'Invalid SMTP port');
    config([
        'mail.default' => 'cjhimo-smtp',
        'mail.mailers.cjhimo-smtp' => [
            'transport' => 'smtp', 'scheme' => 'smtp', 'host' => '127.0.0.1', 'port' => $port, 'timeout' => 8,
        ],
        'queue.default' => 'sync',
        'queue.connections.sync.after_commit' => false,
    ]);
    $configuredFallback = config('services.contact.reply_to');
    $recipient = 'bulk-mail-qa@example.test';
    $run = Str::lower(Str::random(12));
    $examples = [
        [
            'label' => 'Holiday announcement example', 'department' => '',
            'path' => '/admin/email/bulk', 'role' => 'admin', 'scheduled' => false,
            'subject' => 'Holiday Season – Department Operating Schedule and Important Contacts',
            'from_email' => 'eireen@dimmigration.co', 'from_name' => 'Luv, eP',
            'reply_to_email' => 'eireen@dimmigration.co', 'reply_to_name' => 'Luv, eP',
        ],
        [
            'label' => 'Second template with a different Reply-To', 'department' => 'education',
            'path' => '/portal/education/bulk-email', 'role' => 'education', 'scheduled' => true,
            'subject' => 'Education orientation (production verification test)',
            'from_email' => 'education-sender@example.test', 'from_name' => 'Education Updates',
            'reply_to_email' => 'education-replies@example.test', 'reply_to_name' => 'Education Team',
        ],
        [
            'label' => 'Blank Reply-To without a shared inbox', 'department' => 'sales',
            'path' => '/portal/sales/bulk-email', 'role' => 'sales', 'scheduled' => false,
            'subject' => 'Sales announcement (production verification fallback test)',
            'from_email' => 'sales-sender@example.test', 'from_name' => 'Sales Updates',
            'reply_to_email' => null, 'reply_to_name' => null, 'fallback' => null,
        ],
        [
            'label' => 'Blank Reply-To with a shared inbox', 'department' => '',
            'path' => '/admin/email/bulk', 'role' => 'admin', 'scheduled' => false,
            'subject' => 'Shared inbox fallback (production verification test)',
            'from_email' => 'support-sender@example.test', 'from_name' => 'Support Updates',
            'reply_to_email' => null, 'reply_to_name' => null, 'fallback' => 'hello@epathways.ph',
        ],
    ];

    DB::beginTransaction();
    try {
        $lead = Lead::withoutEvents(fn () => Lead::create([
            'first_name' => 'Bulk Mail', 'last_name' => 'QA', 'email' => $recipient, 'stage' => 'Qualified',
        ]));
        foreach ($examples as $index => $example) {
            $fallback = array_key_exists('fallback', $example) ? $example['fallback'] : $configuredFallback;
            $examples[$index]['fallback'] = $fallback;
            config(['services.contact.reply_to' => $fallback]);
            $user = User::query()->where('role', $example['role'])->where('is_active', true)->first();
            if (! $user) {
                $user = User::withoutEvents(fn () => User::create([
                    'name' => 'Bulk Mail QA', 'email' => "bulk-{$run}-{$index}@example.test",
                    'password' => Str::random(48), 'role' => $example['role'], 'is_active' => true,
                ]));
            }
            $template = MessageTemplate::create([
                'name' => $example['label'], 'key' => "cjhimo-{$run}-{$index}",
                'department' => $example['department'], 'channels' => ['email'], 'is_active' => true,
                'email_subject' => $example['subject'], 'email_body' => 'Synthetic Bulk Mail QA. No customer data.',
                'from_email' => $example['from_email'], 'from_name' => $example['from_name'],
                'reply_to_email' => $example['reply_to_email'], 'reply_to_name' => $example['reply_to_name'],
            ]);
            $name = "CJHIMO {$run} {$index}";
            $request = Request::create($origin.$example['path'], 'POST', [
                'name' => $name, 'template_id' => $template->id, 'recipient_lead_ids' => [$lead->id],
                'action' => $example['scheduled'] ? 'schedule' : 'send_now',
                'scheduled_at' => $example['scheduled'] ? now()->addHour()->toIso8601String() : null,
            ]);
            $request->setUserResolver(fn () => $user);
            $route = app('router')->getRoutes()->match($request);
            check($route->getActionName() === BulkEmailController::class.'@store', 'Unexpected campaign form route');
            $request->setRouteResolver(fn () => $route);
            $session = app('session')->driver('array');
            $session->start();
            $request->setLaravelSession($session);
            $app->instance('request', $request);
            $app['redirect']->setSession($session);
            auth()->setUser($user);

            $response = app(BulkEmailController::class)->store($request);
            check($response->getSession()->has('success'), 'Bulk Mail rejected a fixture');
            $campaign = EmailCampaign::query()->where('name', $name)->sole();
            if ($example['scheduled']) {
                check($campaign->status === EmailCampaign::STATUS_SCHEDULED, 'Campaign was not scheduled');
                // Run the scheduled campaign job in this process so mail stays on the private SMTP receiver.
                SendCampaign::dispatchSync($campaign->id);
            }
            $log = $campaign->logs()->sole();
            check($campaign->fresh()->sent_count === 1 && $log->status === 'sent' && $log->sent_at, 'SMTP acceptance was not recorded');
        }
    } finally {
        DB::rollBack();
    }
    check(! MessageTemplate::query()->where('key', 'like', "cjhimo-{$run}-%")->exists(), 'Fixture data was not rolled back');

    echo json_encode(compact('examples', 'recipient'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Bulk Mail production verification failed at line '.$error->getLine().': '.$error::class.
        ($error instanceof RuntimeException ? ' '.$error->getMessage() : '')."\n");
    exit(1);
}
