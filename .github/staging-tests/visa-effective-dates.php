<?php

use App\Models\Lead;
use App\Models\User;
use App\Models\VisaApplication;
use App\Services\Immigration\VisaApplicationService;
use App\Services\Reports\ReportPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$origin = 'https://staging.epathways.co.nz';
$run = getenv('STAGE_FIXTURE_RUN');
if (rtrim((string) config('app.url'), '/') !== $origin || ! preg_match('/^\d+-\d+$/', $run ?: '')) {
    exit(1);
}

// The simulated date, session, and outbound service fakes are local to this CLI process.
config(['session.driver' => 'array']);
Queue::fake();
Mail::fake();
$clock = Carbon::parse('2026-12-05T01:00:00Z');
Carbon::setTestNow($clock);
CarbonImmutable::setTestNow($clock);

$actorEmail = "qa-vtkyps-manager-{$run}@example.test";
$clientEmail = "qa-vtkyps-client-{$run}@example.test";
$step = 'prepare synthetic applications';
$check = static function (bool $passed, string $message): void {
    if (! $passed) {
        throw new RuntimeException($message);
    }
};
$result = 0;
DB::beginTransaction();
try {
    $actor = User::createQuietly(['name' => 'Staging QA Immigration Manager', 'email' => $actorEmail,
        'password' => Str::random(48), 'role' => 'immigration_manager', 'is_active' => true]);
    $first = Lead::createQuietly(['lead_id' => Lead::generateLeadId(), 'tracking_code' => Lead::generateTrackingCode(),
        'first_name' => 'Synthetic', 'last_name' => 'Visa Reporting', 'email' => $clientEmail,
        'is_immigration_case' => true, 'immigration_stage' => 'Visa Lodged', 'inz_visa_type' => 'QA Visa 1',
        'inz_lodged_at' => '2026-11-20']);
    $second = app(VisaApplicationService::class)->startNextVisa($first, 'QA Visa 2', null, $actor);
    $ids = [(int) $first->id, (int) $second->id];
    $linked = VisaApplication::where('root_lead_id', $first->id)->orderBy('sequence')->pluck('lead_id')->map(fn ($id) => (int) $id)->all();
    $check($linked === $ids, 'expected two applications in the same visa history');

    $kernel = app(Kernel::class);
    $cookies = [];
    $token = null;
    $send = function (string $method, string $path, array $input = []) use ($kernel, $actor, $origin, &$cookies, &$token) {
        $attributes = ['HTTP_ACCEPT' => 'text/html, application/xhtml+xml', 'HTTP_X_INERTIA' => 'true',
            'HTTP_REFERER' => $origin.'/portal/immigration/reports'];
        if ($token !== null) {
            $attributes['HTTP_X_CSRF_TOKEN'] = $token;
        }
        $request = Request::create($origin.$path, $method, $input, $cookies, [], $attributes);
        $request->headers->set('X-Inertia-Version', app(\App\Http\Middleware\HandleInertiaRequests::class)->version($request) ?? '');
        Auth::guard()->setUser($actor);
        $response = $kernel->handle($request);
        if ($request->hasSession()) {
            $token = $request->session()->token();
        }
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = $cookie->getValue();
        }
        return $response;
    };
    $report = '/portal/immigration/reports?preset=custom';
    $step = 'initialize the authenticated report session';
    $check($send('GET', $report.'&from=2026-12-05&to=2026-12-05')->getStatusCode() === 200, 'could not open the report');

    $step = 'record both approvals on December 5';
    $effectiveDates = ['2026-12-02', '2026-12-04'];
    foreach ([$first, $second] as $index => $lead) {
        $path = "/portal/immigration/cases/{$lead->id}/outcome";
        $response = $send('POST', $path, ['stage' => 'Approved Visa', 'effective_on' => $effectiveDates[$index], 'notify' => false]);
        $check(in_array($response->getStatusCode(), [302, 303], true), 'outcome route did not redirect');
        $case = $lead->fresh();
        $event = collect($case->stage_history)->last();
        $check($case->immigration_stage === 'Approved Visa' && ($event['effective_on'] ?? null) === $effectiveDates[$index],
            'the actual approval date was not saved on its application');
        $check(ReportPeriod::eventDate($event['at'] ?? null)?->toDateString() === '2026-12-05'
            && (int) ($event['by_id'] ?? 0) === (int) $actor->id, 'the audit date or actor did not match');
    }
    $check($first->fresh()->stage_history[0]['effective_on'] === '2026-12-02', 'Visa 2 changed Visa 1');

    $step = 'compare the three reporting dates';
    foreach (['2026-12-02' => [$ids[0]], '2026-12-04' => [$ids[1]], '2026-12-05' => []] as $date => $expectedIds) {
        $response = $send('GET', $report."&from={$date}&to={$date}");
        $check($response->getStatusCode() === 200, 'report request did not succeed');
        $props = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['props'];
        $approved = collect($props['outcomes']['approved'])->filter(fn ($row) => in_array((int) $row['id'], $ids, true))->values();
        $dates = collect($props['visaStatusDates'])->filter(fn ($row) => in_array((int) $row['id'], $ids, true))->values();
        $check($approved->pluck('id')->map(fn ($id) => (int) $id)->all() === $expectedIds, "wrong approvals on {$date}");
        $check($dates->pluck('id')->map(fn ($id) => (int) $id)->all() === $expectedIds, "wrong status date rows on {$date}");
        foreach ($dates as $row) {
            $check(ReportPeriod::eventDate($row['date'])?->toDateString() === $date
                && ReportPeriod::eventDate($row['recorded_at'])?->toDateString() === '2026-12-05', 'effective and entry dates are not separate');
        }
    }
    echo "PASS: Visa 1 appears in the December 2 report, Visa 2 in December 4, and neither appears as an approval on the December 5 entry date.\n";
} catch (Throwable $error) {
    $safeDetail = get_class($error) === RuntimeException::class ? ': '.$error->getMessage() : '';
    fwrite(STDERR, "FAIL during {$step} (".get_class($error)."){$safeDetail}\n");
    $result = 1;
} finally {
    DB::rollBack();
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
}
if (User::withTrashed()->where('email', $actorEmail)->exists() || Lead::withTrashed()->where('email', $clientEmail)->exists()) {
    fwrite(STDERR, "The synthetic staging records were not removed.\n");
    exit(1);
}
echo "Rolled back the synthetic account and applications.\n";
exit($result);
