<?php

namespace App\Http\Controllers\Portal\Accommodation;

use App\Http\Controllers\Controller;
use App\Models\Property;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PaymentScheduleController extends Controller
{
    private const FIELDS = [
        'property_manager_name',
        'property_manager_phone',
        'property_manager_email',
        'pm_payment_schedule',
    ];

    public function index(Request $request)
    {
        $canManage = $this->canManage($request);
        [$entries, $available] = Property::where('is_active', true)->inPortfolioOrder()
            ->get(['id', 'code', 'address', 'name', ...self::FIELDS])
            ->partition(fn (Property $property) => $this->hasEntry($property->only(self::FIELDS)));

        return inertia('portal/accommodation/PaymentSchedule', [
            'properties' => $entries->map(fn (Property $property) => [
                ...$this->propertyOption($property),
                'manager_name' => $property->property_manager_name,
                'manager_phone' => $property->property_manager_phone,
                'manager_email' => $property->property_manager_email,
                'payment_schedule' => $property->pm_payment_schedule,
                ...($canManage ? ['version' => $this->version($property)] : []),
            ])->values(),
            'canManage' => $canManage,
            'availableProperties' => $canManage ? $available->map($this->propertyOption(...))->values() : [],
            'scheduleOptions' => $canManage ? Property::PAYMENT_SCHEDULES : [],
        ]);
    }

    public function store(Request $request)
    {
        abort_unless($this->canManage($request), 403);
        $id = $request->validate(['property_id' => 'required|integer|min:1'])['property_id'];

        DB::transaction(function () use ($request, $id) {
            $property = $this->lockActiveProperty($id);
            if ($this->hasEntry($property->only(self::FIELDS))) {
                throw ValidationException::withMessages(['property_id' => 'This property already has an entry. Use Edit to update it.']);
            }

            $property->update($this->validateEntry($request, $property));
        });

        return redirect()->route('portal.accommodation.payment-schedule')->with('success', 'Payment schedule entry added.');
    }

    public function update(Request $request, int $property)
    {
        abort_unless($this->canManage($request), 403);
        $version = $request->validate(['version' => 'required|string|size:64'])['version'];

        DB::transaction(function () use ($request, $property, $version) {
            $entry = $this->lockActiveProperty($property);
            $this->assertCurrent($entry, $version);
            $entry->update($this->validateEntry($request, $entry));
        });

        return redirect()->route('portal.accommodation.payment-schedule')->with('success', 'Payment schedule entry updated.');
    }

    public function destroy(Request $request, int $property)
    {
        abort_unless($this->canManage($request), 403);
        $validated = $request->validate([
            'confirmed' => 'accepted',
            'version' => 'required|string|size:64',
        ]);

        DB::transaction(function () use ($property, $validated) {
            $entry = $this->lockActiveProperty($property);
            $this->assertCurrent($entry, $validated['version']);
            $entry->update(array_fill_keys(self::FIELDS, null));
        });

        return redirect()->route('portal.accommodation.payment-schedule')->with('success', 'Payment schedule entry deleted.');
    }

    private function canManage(Request $request): bool
    {
        $user = $request->user();

        return $user?->is_active && ! $request->attributes->has('user_view_actor')
            && in_array(strtolower(trim((string) $user->email)), config('accommodation.payment_schedule_editors'), true);
    }

    private function lockActiveProperty(int $id): Property
    {
        return Property::where('is_active', true)->lockForUpdate()->findOrFail($id);
    }

    private function validateEntry(Request $request, Property $property): array
    {
        $schedules = Property::PAYMENT_SCHEDULES;
        if (filled($property->pm_payment_schedule)) {
            $schedules[] = $property->pm_payment_schedule;
        }

        $data = $request->validate([
            'property_manager_name' => 'nullable|string|max:255',
            'property_manager_phone' => 'nullable|string|max:50',
            'property_manager_email' => 'nullable|string|email:rfc|max:255',
            'pm_payment_schedule' => ['nullable', Rule::in($schedules)],
        ]);
        $values = array_replace($property->only(self::FIELDS), $data);
        if (! $this->hasEntry($values)) {
            throw ValidationException::withMessages(['entry' => 'Enter at least one contact or payment schedule detail.']);
        }

        return $values;
    }

    private function hasEntry(array $values): bool
    {
        return array_filter($values, fn ($value) => filled($value)) !== [];
    }

    private function version(Property $property): string
    {
        return hash('sha256', json_encode($property->only(self::FIELDS), JSON_THROW_ON_ERROR));
    }

    private function assertCurrent(Property $property, string $version): void
    {
        if (! $this->hasEntry($property->only(self::FIELDS)) || ! hash_equals($this->version($property), $version)) {
            throw ValidationException::withMessages(['version' => 'This entry changed. Reopen it before trying again.']);
        }
    }

    private function propertyOption(Property $property): array
    {
        return [
            'id' => $property->id,
            'code' => $property->code,
            'address' => $property->address ?: $property->name,
        ];
    }
}
