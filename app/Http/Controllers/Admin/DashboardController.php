<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Lead;
use App\Models\LeadTask;
use App\Models\SystemTicket;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $today = CarbonImmutable::today();
        $period = $request->query('period', 'Month');
        if (! in_array($period, ['Day', 'Week', 'Month', 'Year'], true)) {
            $period = 'Month';
        }
        [$start, $end] = match ($period) {
            'Day' => [$today, $today->addDay()],
            'Week' => [$today->startOfWeek(1), $today->startOfWeek(1)->addWeek()],
            'Year' => [$today->startOfYear(), $today->startOfYear()->addYear()],
            default => [$today->startOfMonth(), $today->startOfMonth()->addMonth()],
        };

        $leads = Lead::where('created_at', '>=', $start)->where('created_at', '<', $end);
        $tasks = LeadTask::where('completed', false)
            ->where('created_at', '>=', $start)->where('created_at', '<', $end);
        $bookings = Booking::where('appointment_date', '>=', $start->toDateString())
            ->where('appointment_date', '<', $end->toDateString());

        $first = $today->startOfMonth()->subMonths(5);
        $months = collect(range(0, 5))->map(function ($index) use ($first) {
            $month = $first->addMonths($index);

            return [$month->format('M'), Lead::where('created_at', '>=', $month)
                ->where('created_at', '<', $month->addMonth())->count()];
        });

        return Inertia::render('admin/Dashboard', [
            'ticketSummary' => SystemTicket::dashboardSummary(),
            'period' => $period,
            'today' => $today->toDateString(),
            'months' => $months,
            'kpis' => [
                'leads' => $leads->count(),
                'converted' => $leads->convertedClients()->count(),
                'open_tasks' => $tasks->count(),
                'bookings' => $bookings->count(),
            ],
            'bookings' => $bookings->latest('created_at')->latest('id')->limit(5)
                ->get(['id', 'service_type', 'appointment_date', 'status'])
                ->map(fn (Booking $booking) => [
                    'id' => $booking->id,
                    'service' => $booking->service_type,
                    'date' => $booking->appointment_date->format('d M Y'),
                    'status' => $booking->status,
                ]),
        ]);
    }
}
