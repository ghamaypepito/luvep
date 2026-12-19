<?php
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$run = getenv('QA_RUN');
$origin = 'https://staging.epathways.co.nz';
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    throw new RuntimeException('Staging fixture guards did not match.');
}
$email = "qa-petkev-{$run}@example.test";
$recipient = "jamie.reyes-{$run}@example.test";
$subject = 'January intake follow-up';
$mode = getenv('QA_MODE');
if ($mode === 'cleanup') {
    DB::transaction(function () use ($email, $recipient) {
        $user = User::where('email', $email)->first();
        if (! $user) return;
        MessageLog::where('triggered_by_user_id', $user->id)->where('source', 'compose')->delete();
        Lead::where('agent_id', $user->id)->where('email', $recipient)->first()?->forceDelete();
        $user->delete();
    });
    echo '{}';
    exit;
}
if ($mode !== 'setup') exit(1);
foreach (['QA_CONTROLLER' => 'app/Http/Controllers/ComposeController.php', 'QA_VIEW' => 'resources/js/components/email/ComposeView.jsx'] as $variable => $file) {
    if (! hash_equals((string) getenv($variable), hash_file('sha256', $file))) {
        throw new RuntimeException('Staging revision does not match this verification.');
    }
}
$password = Str::random(48);
DB::transaction(function () use ($email, $recipient, $password, $subject) {
    $user = User::withoutEvents(fn () => User::create([
        'name' => 'Education Search QA', 'email' => $email, 'password' => $password,
        'role' => 'agent', 'is_active' => true, 'portal_access' => ['education'],
    ]));
    $lead = Lead::withoutEvents(fn () => Lead::create([
        'first_name' => 'Jamie', 'last_name' => 'Reyes', 'email' => $recipient, 'agent_id' => $user->id,
    ]));
    $common = [
        'source' => 'compose', 'channel' => 'email', 'triggered_by_user_id' => $user->id,
        'status' => 'sent', 'body' => '<p>Thanks for your interest in the January intake. Here is your study plan.</p>',
    ];
    $previousDate = now()->subMonths(4);
    $old = MessageLog::create($common + [
        'recipient_type' => 'lead', 'recipient_id' => $lead->id, 'recipient_address' => $recipient,
        'subject' => $subject, 'sent_at' => $previousDate,
    ]);
    $old->forceFill(['created_at' => $previousDate])->save();
    $date = now();
    $rows = [];
    for ($index = 1; $index <= 101; $index++) {
        $rows[] = $common + [
            'recipient_type' => 'raw', 'recipient_address' => 'school@example.test',
            'subject' => 'Recent programme update '.$index, 'created_at' => $date, 'updated_at' => $date, 'sent_at' => $date,
        ];
    }
    MessageLog::insert($rows);
});
echo json_encode(compact('origin', 'email', 'recipient', 'password', 'subject'), JSON_THROW_ON_ERROR);
