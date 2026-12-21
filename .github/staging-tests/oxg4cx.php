<?php

use App\Models\Lead;
use App\Models\User;
use App\Services\Reports\EducationReportService;
use App\Services\Reports\ReportPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$run = getenv('QA_RUN');
if (DB::connection()->getDatabaseName() !== 'epathways_staging' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);
$mode = getenv('QA_MODE');
$prefix = "QA Status Totals {$run}";
$email = "qa-oxg-{$run}@example.test";
try {
    if ($mode === 'cleanup') {
        Lead::query()->where('first_name', $prefix)->delete();
        if ($user = User::where('email', $email)->first()) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->forceFill(['is_active' => false, 'password' => Str::random(64), 'remember_token' => null])->saveQuietly();
            $user->deleteQuietly();
        }
        echo '{}';
        exit;
    }
    if (! hash_equals((string) getenv('QA_HASH'), hash_file('sha256', 'app/Services/Reports/EducationReportService.php'))) exit(1);
    $periods = [];
    foreach (['today', 'this_week', 'last_week'] as $preset) {
        $periods[$preset] = ReportPeriod::fromRequest(Request::create('/portal/education/reports', 'GET', compact('preset')));
    }
    $password = Str::random(48);
    $result = DB::transaction(function () use ($email, $prefix, $password, $periods) {
        $viewer = User::withoutEvents(fn () => User::create([
            'name' => 'Education QA Viewer', 'role' => 'education', 'email' => $email, 'password' => $password, 'is_active' => true,
        ]));
        auth()->setUser($viewer);
        $readCards = function () use ($periods) {
            $cards = [];
            foreach ($periods as $preset => $period) {
                $data = app(EducationReportService::class)->build($period);
                $cards[$preset] = collect($data['departments']['education']['stages'])->firstWhere('stage', 'Proposal Sent')
                    ?? ['count' => 0, 'accumulated' => 0];
            }
            return $cards;
        };
        $before = $readCards();
        $dates = [
            'Today' => $periods['today']->start,
            'Yesterday' => $periods['today']->start->subSecond(),
            'Last week' => $periods['last_week']->start,
            'Earlier' => $periods['last_week']->start->subSecond(),
        ];
        foreach ($dates as $label => $at) {
            $event = ['department' => 'education', 'stage' => 'Proposal Sent', 'at' => $at->utc()->toIso8601String()];
            Lead::withoutEvents(fn () => Lead::create([
                'first_name' => $prefix, 'last_name' => $label, 'is_student' => true, 'education_stage' => 'Proposal Sent',
                'stage_history' => [$event, $event],
            ]));
        }
        $after = $readCards();
        $result = [];
        foreach ($periods as $preset => $period) {
            $current = collect($dates)->filter(fn ($at) => $period->contains($at))->count();
            $prior = collect($dates)->filter(fn ($at) => $at->lt($period->start))->count();
            if ($after[$preset]['count'] !== $before[$preset]['count'] + $current
                || $after[$preset]['accumulated'] !== $before[$preset]['accumulated'] + $prior) {
                throw new RuntimeException('Recorded history did not reconcile for '.$preset);
            }
            $result[$preset] = ['count' => $after[$preset]['count'], 'accumulated' => $after[$preset]['accumulated'],
                'current_fixture_count' => $current];
        }
        return $result;
    });
    echo json_encode(['periods' => $result] + compact('email', 'password', 'prefix'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Education totals fixture failed during '.$mode.' ('.$error::class.' at '.basename($error->getFile()).':'.$error->getLine().').'.PHP_EOL);
    exit(1);
}
