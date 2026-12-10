<?php

namespace App\Http\Controllers\Portal\Accommodation;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\RentPayment;
use App\Models\Tenant;
use App\Support\FinancePropertyName;
use App\Support\RentRoll;
use App\Support\WeeklyRentCharge;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RentUtilitiesController extends Controller
{
    public function index(Request $request)
    {
        $weeksCount = max(1, min(30, (int) $request->integer('weeks', 3)));

        $filter = $request->validate([
            'start' => ['nullable', 'date_format:Y-m-d'],
            'view' => ['nullable', 'in:active,archived'],
        ]);
        $archived = ($filter['view'] ?? null) === 'archived';
        $start = isset($filter['start'])
            ? Carbon::parse($filter['start'], 'Pacific/Auckland')
            : Carbon::today('Pacific/Auckland')->subWeeks($weeksCount - 1);
        $start = RentRoll::snapToMonday($start);

        $columns = RentRoll::weekColumns($start, $weeksCount);
        $weekStarts = array_column($columns, 'start');
        $firstWeek = $weekStarts[0];
        $end = $start->copy()->addWeeks($weeksCount)->toDateString();
        $inWindow = fn ($q) => $q->where('week_start', '>=', $firstWeek)->where('week_start', '<', $end);
        $currentWeek = WeeklyRentCharge::currentWeek();
        $properties = Property::inPortfolioOrder()->get(['id', 'code', 'address', 'name', 'city', 'suburb', 'finance_display_name'])->keyBy('id');
        $propertyOrder = $properties->keys()->flip();
        $charges = $inWindow(DB::table(WeeklyRentCharge::TABLE))->get()->groupBy('tenant_id');
        $tenants = Tenant::withTrashed()
            ->when($archived, fn ($q) => $q->whereNotNull('finance_rent_roll_archived_at'),
                fn ($q) => $q->whereNull('finance_rent_roll_archived_at'))
            ->where(fn ($q) => $q
            ->where(fn ($active) => $active->active()->whereNull('deleted_at'))
            ->orWhere('finance_rent_roll_included', true)
            ->orWhereNotNull('finance_rent_roll_archived_at')
            ->orWhereHas('rentPayments', $inWindow)->orWhereIn('id', $charges->keys()))
            ->with(['rentPayments' => $inWindow])->get();
        $rates = DB::table(WeeklyRentCharge::RATES)->whereIn('tenant_id', $tenants->modelKeys())
            ->where('week_start', '<=', max(end($weekStarts), $currentWeek))
            ->orderBy('week_start', 'desc')->get()->groupBy('tenant_id');

        $rows = [];
        foreach ($tenants as $tenant) {
            $active = ! $tenant->trashed() && in_array($tenant->current_status, Tenant::ACTIVE_STATUSES, true);
            $editable = ! $archived && ! $tenant->trashed() && ($active
                || ($tenant->finance_rent_roll_included && $tenant->current_status === 'pending_payment'));
            $tenantRates = $rates->get($tenant->id, collect());
            $currentRate = $tenantRates->first(fn ($rate) => $rate->week_start <= $currentWeek);
            $name = $tenant->finance_display_name ?: $tenant->display_name;
            $weekly = $charges->get($tenant->id, collect())->keyBy('week_start');
            $payments = $tenant->rentPayments->keyBy(fn ($payment) => $payment->week_start->toDateString());
            $startDate = $tenant->residency_started_on ?? $tenant->contract_start;
            $firstTenancyWeek = $startDate ? RentRoll::snapToMonday($startDate)->toDateString() : null;
            $currentGroup = $tenant->property_id ?? 'unknown';
            if ($archived || ($editable && (! $firstTenancyWeek || $firstTenancyWeek < $end || ! $active))) {
                $rows[$currentGroup][$tenant->id] = [
                    'id' => $tenant->id, 'display_name' => $name,
                    'weekly_rent_nzd' => (float) ($currentRate->weekly_rent_nzd ?? $tenant->weekly_rent_nzd),
                    'weekly_utilities_nzd' => (float) ($currentRate->weekly_utilities_nzd ?? $tenant->weekly_utilities_nzd),
                    'can_edit_rates' => $editable, 'can_edit_payments' => ! $archived && $active,
                    'can_archive' => ! $archived && ! $tenant->trashed(),
                    'can_restore' => $archived && ! $tenant->trashed(),
                    'incoming' => $tenant->current_status === 'pending_payment',
                    'first_tenancy_week' => $firstTenancyWeek,
                    'weekly' => [],
                ];
            }
            foreach ($weekStarts as $week) {
                $charge = $weekly->get($week);
                $payment = $payments->get($week);
                $preview = ! $archived && $active && $week >= $currentWeek && (! $firstTenancyWeek || $firstTenancyWeek <= $week);
                if (! $charge && ! $payment && ! $preview) {
                    continue;
                }
                $propertyId = $charge ? $charge->property_id : $tenant->property_id;
                $key = $propertyId ?? 'unknown';
                $rows[$key][$tenant->id] ??= [
                    'id' => $tenant->id, 'display_name' => $name,
                    'weekly_rent_nzd' => (float) $tenant->weekly_rent_nzd,
                    'weekly_utilities_nzd' => (float) $tenant->weekly_utilities_nzd,
                    'can_edit_rates' => false,
                    'can_edit_payments' => ! $archived && ! $tenant->trashed(),
                    'can_archive' => ! $archived && ! $tenant->trashed(),
                    'weekly' => [],
                ];
                $rate = $preview && ! $charge ? $tenantRates->first(fn ($rate) => $rate->week_start <= $week) : null;
                $rows[$key][$tenant->id]['weekly'][$week] = [
                    'due' => $charge ? (float) $charge->due_nzd : ($preview
                        ? ($rate ? round((float) $rate->weekly_rent_nzd + (float) $rate->weekly_utilities_nzd, 2) : (float) $tenant->weekly_total_due)
                        : null),
                    'received' => $payment ? (float) $payment->amount_nzd : null,
                    'captured' => $charge !== null,
                ];
                if ($payment?->received_on) {
                    $rows[$key][$tenant->id]['weekly'][$week]['received_on'] = $payment->received_on->toDateString();
                }
            }
        }

        $groups = collect($rows)
            ->sortBy(fn ($group, $id) => $propertyOrder->get($id, PHP_INT_MAX))
            ->map(function ($group, $id) use ($properties) {
                $property = $properties->get($id);

                return [
                    'property_id' => $id,
                    'property_code' => $property?->code,
                    'property_address' => $property ? FinancePropertyName::for($property) : 'Historical payments without a verified property',
                    'tenants' => collect($group)->sortBy('display_name')->values(),
                ];
            })->values();

        return inertia('portal/accommodation/RentUtilities', [
            'groups' => $groups,
            'weeks' => $columns,
            'window' => ['start' => $start->toDateString(), 'weeks' => $weeksCount],
            'archived' => $archived,
            'currentWeek' => $currentWeek,
            'incomingTenants' => $archived ? [] : Tenant::query()->where('current_status', 'pending_payment')
                ->where('finance_rent_roll_included', false)->whereNull('finance_rent_roll_archived_at')
                ->whereIn('property_id', $properties->keys())->get()
                ->map(fn ($tenant) => [
                    'id' => $tenant->id,
                    'label' => $tenant->display_name.' · '.FinancePropertyName::for($properties[$tenant->property_id]),
                    'display_name' => $tenant->display_name,
                    'weekly_rent_nzd' => $tenant->weekly_rent_nzd,
                    'weekly_utilities_nzd' => $tenant->weekly_utilities_nzd,
                ])->sortBy('label')->values(),
        ]);
    }

    public function manageEntry(Request $request, Tenant $tenant)
    {
        $currentWeek = WeeklyRentCharge::currentWeek();
        $data = $request->validate([
            'action' => ['required', 'in:add,edit,archive,restore'],
            'confirmed' => ['exclude_unless:action,archive', 'required', 'accepted'],
            'display_name' => ['nullable', 'string', 'max:255'],
            'effective_week' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$currentWeek],
            'weekly_rent_nzd' => ['exclude_without:effective_week', 'required_with:effective_week', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'weekly_utilities_nzd' => ['exclude_without:effective_week', 'required_with:effective_week', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
        ]);

        DB::transaction(function () use ($tenant, $data, $currentWeek) {
            $current = Tenant::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $action = $data['action'];
            if ($action === 'archive' || $action === 'restore') {
                $current->finance_rent_roll_archived_at = $action === 'archive' ? now() : null;
                $current->save();

                return;
            }

            $pending = $current->current_status === 'pending_payment' && $current->property_id;
            abort_if($current->finance_rent_roll_archived_at, 422);
            abort_unless($action === 'add'
                ? $pending
                : (in_array($current->current_status, Tenant::ACTIVE_STATUSES, true)
                    || ($pending && $current->finance_rent_roll_included)), 422);
            if ($action === 'add') {
                $current->finance_rent_roll_included = true;
            }
            $current->finance_display_name = $data['display_name'] ?? null;

            if (! empty($data['effective_week'])) {
                $week = $data['effective_week'];
                if (RentRoll::snapToMonday(Carbon::parse($week, 'Pacific/Auckland'))->toDateString() !== $week
                    || ($week === $currentWeek && (DB::table(WeeklyRentCharge::TABLE)
                        ->where('tenant_id', $tenant->id)->where('week_start', $week)->exists()
                        || $current->rentPayments()->where('week_start', $week)->exists()))) {
                    throw ValidationException::withMessages(['effective_week' => 'Choose a Monday with no recorded charge or payment for the current week.']);
                }
                DB::table(WeeklyRentCharge::RATES)->updateOrInsert(
                    ['tenant_id' => $tenant->id, 'week_start' => $week],
                    ['weekly_rent_nzd' => $data['weekly_rent_nzd'], 'weekly_utilities_nzd' => $data['weekly_utilities_nzd']],
                );
            }
            $current->save();
        });

        return redirect()->back();
    }

    public function savePayment(Request $request, Tenant $tenant)
    {
        $data = $request->validate([
            'week_start' => ['required', 'date'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'received_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:'.Carbon::today('Pacific/Auckland')->toDateString()],
        ]);

        $weekStart = RentRoll::snapToMonday(Carbon::parse($data['week_start'], 'Pacific/Auckland'));
        $amount = $data['amount'] ?? null;

        DB::transaction(function () use ($tenant, $weekStart, $amount, $data) {
            $current = Tenant::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            abort_if($current->finance_rent_roll_archived_at, 422);
            if ($weekStart->toDateString() === WeeklyRentCharge::currentWeek()) {
                WeeklyRentCharge::captureCurrent($current);
            }
            if ($amount === null || (float) $amount === 0.0) {
                RentPayment::where('tenant_id', $tenant->id)->where('week_start', $weekStart)->delete();
            } else {
                RentPayment::updateOrCreate(
                    ['tenant_id' => $tenant->id, 'week_start' => $weekStart],
                    ['amount_nzd' => $amount, ...array_intersect_key($data, ['received_on' => true])],
                );
            }
        });

        return redirect()->back();
    }

    /** Set a tenant's weekly rent + utilities directly from the rent roll. */
    public function saveRentUtilities(Request $request, Tenant $tenant)
    {
        $data = $request->validate([
            'weekly_rent_nzd' => ['nullable', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'weekly_utilities_nzd' => ['nullable', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
        ]);

        DB::transaction(function () use ($tenant, $data) {
            $current = Tenant::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            abort_if($current->finance_rent_roll_archived_at, 422);
            $current->update([
                'weekly_rent_nzd' => $data['weekly_rent_nzd'] ?? 0,
                'weekly_utilities_nzd' => $data['weekly_utilities_nzd'] ?? 0,
            ]);
        });

        return redirect()->back();
    }
}
