<?php

namespace App\Console\Commands\Hr;

use App\Models\HrEmployee;
use App\Services\Hr\ClockService;
use Illuminate\Console\Command;

class ConnectLegacyClocks extends Command
{
    protected $signature = 'hr:connect-legacy-clocks {--apply : Connect eligible recorded open clocks; default is a read-only candidate listing}';

    protected $description = 'Connect active employees to an existing unambiguous recent legacy clock without a new clock-in';

    public function handle(ClockService $clock): int
    {
        if (! config('hr.enabled')) {
            $this->info('HR is disabled; no clocks changed.');

            return self::SUCCESS;
        }
        $connected = 0;
        $skipped = 0;
        HrEmployee::where('status', 'active')->orderBy('id')->chunkById(100, function ($employees) use ($clock, &$connected, &$skipped) {
            foreach ($employees as $employee) {
                if (! $this->option('apply')) {
                    $this->line('Employee '.$employee->id.': read-only candidate; apply validates schedule, age, conflicts and record status.');

                    continue;
                }
                if ($clock->connectLegacyClock($employee)) {
                    $connected++;
                    $this->line('Connected employee '.$employee->id.' to the original recorded clock-in.');
                } else {
                    $skipped++;
                }
            }
        });
        $this->info($this->option('apply') ? "Connected: {$connected}; unchanged: {$skipped}." : 'Dry run; no attendance records changed.');

        return self::SUCCESS;
    }
}
