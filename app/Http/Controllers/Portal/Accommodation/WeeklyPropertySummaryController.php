<?php

namespace App\Http\Controllers\Portal\Accommodation;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\FinancePropertyName;
use App\Support\RentRoll;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WeeklyPropertySummaryController extends Controller
{
    private const TABLE = 'accommodation_weekly_property_finances';

    public function index(Request $request)
    {
        $filter = $request->validate([
            'week' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'category' => ['sometimes', Rule::in(['rent', 'utilities'])],
            'view' => ['sometimes', Rule::in(['active', 'archived'])],
        ]);
        $week = $this->monday($filter['week'] ?? null);
        $category = $filter['category'] ?? 'rent';
        $archived = ($filter['view'] ?? 'active') === 'archived';
        $entries = DB::table(self::TABLE)->where('week_start', $week->toDateString())
            ->where('category', $category)->get()->keyBy('property_id');

        $properties = Property::inPortfolioOrder()->get([
            'id', 'name', 'code', 'address', 'city', 'suburb', 'is_active', 'finance_display_name',
            'finance_summary_included', 'finance_summary_archived_at',
        ]);
        $listed = fn (Property $property) => $property->is_active || $property->finance_summary_included || $entries->has($property->id);
        $rows = $properties->filter(fn (Property $property) => $archived
            ? $property->finance_summary_archived_at !== null
            : $property->finance_summary_archived_at === null && $listed($property))
            ->map(fn (Property $property) => [
                'id' => $property->id,
                'name' => FinancePropertyName::for($property),
                'revenue_nzd' => $entries->get($property->id)?->revenue_nzd,
                'cost_nzd' => $entries->get($property->id)?->cost_nzd,
                'version' => $entries->get($property->id)?->version ?? 0,
            ])->values();

        return inertia('portal/accommodation/WeeklyPropertySummary', [
            'rows' => $rows,
            'week' => [
                'start' => $week->toDateString(), 'end' => $week->copy()->addDays(6)->toDateString(),
                'previous' => $week->copy()->subWeek()->toDateString(), 'next' => $week->copy()->addWeek()->toDateString(),
            ],
            'category' => $category,
            'archived' => $archived,
            'addableProperties' => $properties->filter(fn (Property $property) => $property->finance_summary_archived_at !== null || ! $listed($property))
                ->map(fn (Property $property) => ['id' => $property->id, 'name' => FinancePropertyName::for($property), 'code' => $property->code])->values(),
        ]);
    }

    public function manageEntry(Request $request, Property $property)
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['add', 'edit', 'archive'])],
            'display_name' => ['nullable', 'string', 'max:255'],
            'confirmed' => ['exclude_unless:action,archive', 'required', 'accepted'],
        ]);
        DB::transaction(function () use ($property, $data) {
            $current = Property::whereKey($property->id)->lockForUpdate()->firstOrFail();
            if ($data['action'] === 'add') {
                $current->finance_summary_included = true;
                $current->finance_summary_archived_at = null;
            }
            if (in_array($data['action'], ['add', 'edit'], true) && array_key_exists('display_name', $data)) {
                $current->finance_display_name = $data['display_name'];
            }
            if ($data['action'] === 'edit' && $current->finance_summary_archived_at !== null) {
                throw ValidationException::withMessages(['action' => 'Restore this property before editing its display name.']);
            }
            if ($data['action'] === 'archive') {
                $current->finance_summary_archived_at ??= now();
            }
            $current->save();
        });

        return back()->with('success', 'Finance property entry saved.');
    }

    public function update(Request $request, Property $property)
    {
        $data = $request->validate([
            'week' => ['required', 'date_format:Y-m-d'],
            'category' => ['required', Rule::in(['rent', 'utilities'])],
            'revenue_nzd' => ['present', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'cost_nzd' => ['present', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'version' => ['required', 'integer', 'min:0'],
        ]);
        $key = [
            'week_start' => $this->monday($data['week'])->toDateString(),
            'category' => $data['category'],
            'property_id' => $property->id,
        ];

        DB::transaction(function () use ($property, $key, $data) {
            $current = Property::whereKey($property->id)->lockForUpdate()->firstOrFail();
            $existing = DB::table(self::TABLE)->where($key)->first();
            abort_unless($current->finance_summary_archived_at === null
                && ($current->is_active || $current->finance_summary_included || $existing !== null), 404);
            if ((int) $data['version'] !== (int) ($existing?->version ?? 0)) {
                throw ValidationException::withMessages(['version' => 'This property summary changed. Reload before saving.']);
            }
            if (! $existing && $data['revenue_nzd'] === null && $data['cost_nzd'] === null) {
                return;
            }
            DB::table(self::TABLE)->upsert([
                [...$key, 'revenue_nzd' => $data['revenue_nzd'], 'cost_nzd' => $data['cost_nzd'],
                    'version' => (int) $data['version'] + 1, 'created_at' => now(), 'updated_at' => now()],
            ], array_keys($key), ['revenue_nzd', 'cost_nzd', 'version', 'updated_at']);
        });

        return back()->with('success', 'Weekly property summary saved.');
    }

    private function monday(?string $date): Carbon
    {
        return RentRoll::snapToMonday($date ? Carbon::parse($date, 'Pacific/Auckland') : Carbon::today('Pacific/Auckland'));
    }
}
