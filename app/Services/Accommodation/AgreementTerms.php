<?php

namespace App\Services\Accommodation;

use App\Models\Property;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AgreementTerms
{
    public const SIGNATORY = 'Alane Beryl Lozada';

    public const SIGNATORY_EMAIL = 'alane@ferdzservices.com';

    public const MAX_SUBTENANTS = 10;

    public function signatory(): ?User
    {
        $matches = User::where('email', self::SIGNATORY_EMAIL)->where('is_active', true)
            ->whereIn('role', ['accommodation', 'admin', 'super_admin'])->get();

        return $matches->count() === 1 && $matches->first()->hasSignature() ? $matches->first() : null;
    }

    public function calculate(array $data, bool $issuing = false, ?string $agreementType = null): array
    {
        $standard = $agreementType === 'standard_flatmate';
        $shortTerm = $agreementType === 'transient_flatmate';
        $wholeProperty = $agreementType === 'whole_property';
        $data = Arr::only($data, ['property_id', 'notes', 'subtenants', 'tenancy', 'costs', 'bank']);
        if (is_array($data['tenancy'] ?? null)) {
            $data['tenancy'] = Arr::only($data['tenancy'], ['commence_date', 'move_in_date', 'duration', 'duration_unit', 'weekly_rent', 'utility_amount', 'utility_option', 'bill_coordinator', 'move_in_time', 'move_out_time', 'room_shared', 'room_shared_max', 'room_type', 'rent_day']);
        }
        if (is_array($data['costs'] ?? null)) {
            $data['costs'] = Arr::only($data['costs'], ['bond', 'deposit', 'advance_weeks']);
        }
        if (is_array($data['bank'] ?? null)) {
            $data['bank'] = Arr::only($data['bank'], ['particular', 'reference', 'account_name']);
        }
        $required = $issuing ? 'required' : 'nullable';
        $money = ['nullable', 'numeric', 'min:0', 'max:9999999.99', 'regex:/^\d+(?:\.\d{1,2})?$/'];
        $option = data_get($data, 'tenancy.utility_option');
        if (is_int($option)) {
            $data['tenancy']['utility_option'] = $option = (string) $option;
        }
        $includesUtilities = $standard && $option === '1';
        $hasCoordinator = $standard && $option === '2';
        Validator::make(['data' => $data], [
            'data.property_id' => [$required, 'integer', Rule::exists('accommodation_properties', 'id')->where('is_active', true)],
            'data.notes' => 'nullable|string|max:3000',
            'data.subtenants' => [$required, 'array', 'list', 'min:1', 'max:'.self::MAX_SUBTENANTS],
            'data.subtenants.*' => 'required|array',
            'data.subtenants.*.first_name' => [$required, 'string', 'max:100'],
            'data.subtenants.*.last_name' => 'nullable|string|max:100',
            'data.subtenants.*.email' => 'nullable|email|max:200',
            'data.subtenants.*.mobile' => 'nullable|string|max:50',
            'data.subtenants.*.passport_id' => 'nullable|string|max:100',
            'data.subtenants.*.expiry_date' => 'nullable|date_format:Y-m-d',
            'data.subtenants.*.dob' => 'nullable|date_format:Y-m-d',
            'data.subtenants.*.current_address' => 'nullable|string|max:500',
            'data.subtenants.*.visa_type' => 'nullable|string|max:200',
            'data.subtenants.*.relationship' => 'nullable|string|max:200',
            'data.tenancy' => 'nullable|array',
            'data.tenancy.commence_date' => [$required, 'date_format:Y-m-d'],
            'data.tenancy.move_in_date' => [$required, 'date_format:Y-m-d'],
            'data.tenancy.duration' => [$required, 'integer', 'min:1', 'max:120'],
            'data.tenancy.duration_unit' => [$required, 'in:days,weeks,months'],
            'data.tenancy.weekly_rent' => [$required, ...array_slice($money, 1)],
            'data.tenancy.utility_amount' => [$issuing && $includesUtilities ? 'required' : 'nullable', ...array_slice($money, 1)],
            'data.tenancy.utility_option' => [$issuing && ($standard || $wholeProperty) ? 'required' : 'nullable', 'string', 'in:1,2'],
            'data.tenancy.bill_coordinator' => [$issuing && $hasCoordinator ? 'required' : 'nullable', 'string', 'max:200'],
            'data.tenancy.move_in_time' => 'nullable|date_format:H:i',
            'data.tenancy.move_out_time' => 'nullable|date_format:H:i',
            'data.tenancy.room_shared' => 'nullable|boolean',
            'data.tenancy.room_shared_max' => 'nullable|integer|min:0|max:20',
            'data.tenancy.room_type' => 'nullable|string|max:100',
            'data.tenancy.rent_day' => 'nullable|in:Monday,Tuesday,Wednesday,Thursday,Friday,Saturday,Sunday',
            'data.bank' => 'nullable|array',
            'data.bank.particular' => 'nullable|string|max:200',
            'data.bank.reference' => 'nullable|string|max:200',
            'data.bank.account_name' => 'nullable|string|max:200',
            'data.costs' => 'nullable|array',
            'data.costs.bond' => $money,
            'data.costs.deposit' => $money,
            'data.costs.advance_weeks' => [$standard || $shortTerm ? 'nullable' : $required, 'integer', 'min:1', 'max:52'],
        ])->validate();
        $data['subtenants'] = array_map(fn ($person) => Arr::only($person, ['first_name', 'last_name', 'email', 'mobile', 'passport_id', 'expiry_date', 'dob', 'current_address', 'visa_type', 'relationship']), $data['subtenants'] ?? []);

        $t = $data['tenancy'] ?? [];
        $c = $data['costs'] ?? [];
        $weeklyUtilities = $includesUtilities && isset($t['utility_amount'])
            ? $this->cents($t['utility_amount']) * count($data['subtenants']) : null;
        $weekly = $this->cents($t['weekly_rent'] ?? 0) + ($weeklyUtilities ?? 0);
        if ($agreementType !== null) {
            $t['weekly_utilities_total'] = $weeklyUtilities === null ? null : $this->money($weeklyUtilities);
            if (! $includesUtilities) {
                unset($t['utility_amount']);
            }
            if (! $hasCoordinator) {
                unset($t['bill_coordinator']);
            }
        }
        if ($standard || $shortTerm) {
            $c['bond'] = $c['deposit'] = $this->money($weekly);
        }
        if ($standard) {
            $c['advance_weeks'] = 1;
        }
        if ($shortTerm) {
            unset($c['advance_weeks']);
        }
        $t['end_date'] = '';
        if (! empty($t['commence_date']) && ! empty($t['duration']) && ! empty($t['duration_unit'])) {
            $start = CarbonImmutable::parse($t['commence_date'], 'Pacific/Auckland');
            $end = match ($t['duration_unit']) {
                'months' => $start->addMonthsNoOverflow((int) $t['duration']),
                'weeks' => $start->addWeeks((int) $t['duration']),
                'days' => $start->addDays((int) $t['duration']),
            };
            $t['end_date'] = $end->subDay()->toDateString();
            $t['move_out_date'] = $t['end_date'];
            $t['term'] = $t['duration'].' '.((int) $t['duration'] === 1 ? rtrim($t['duration_unit'], 's') : $t['duration_unit']);
        }
        if ($t['end_date'] && ! empty($t['move_in_date'])
            && ($t['move_in_date'] < $t['commence_date'] || $t['move_in_date'] > $t['end_date'])) {
            throw ValidationException::withMessages(['data.tenancy.move_in_date' => 'Move-in must fall within the agreed tenancy dates.']);
        }
        $c['rent_advance_from'] = $c['rent_advance_to'] = '';
        $c['prorated_days'] = 0;
        $chargeStart = $shortTerm ? ($t['commence_date'] ?? null) : ($t['move_in_date'] ?? null);
        if ($chargeStart) {
            $start = CarbonImmutable::parse($chargeStart, 'Pacific/Auckland');
            // First complete Monday-Sunday period; any preceding partial week is separate.
            $from = $start->isMonday() ? $start : $start->next(CarbonImmutable::MONDAY);
            $c['prorated_days'] = (int) $start->diffInDays($from);
            if (! empty($c['advance_weeks']) || ($shortTerm && $t['end_date'])) {
                $c['rent_advance_from'] = $from->toDateString();
                $c['rent_advance_to'] = $shortTerm
                    ? $t['end_date'] : $from->addWeeks((int) $c['advance_weeks'])->subDay()->toDateString();
                // Never quote rent beyond a short tenancy. The final week is pro-rated too.
                if ($t['end_date'] && $c['rent_advance_to'] > $t['end_date']) {
                    $c['rent_advance_to'] = $t['end_date'];
                }
                if ($t['end_date'] && $c['rent_advance_from'] > $t['end_date']) {
                    $c['rent_advance_from'] = $c['rent_advance_to'] = '';
                    $c['prorated_days'] = (int) $start->diffInDays(CarbonImmutable::parse($t['end_date'], 'Pacific/Auckland')->addDay());
                }
            }
        }
        $advanceDays = $c['rent_advance_from'] && $c['rent_advance_to']
            ? (int) CarbonImmutable::parse($c['rent_advance_from'])->diffInDays(CarbonImmutable::parse($c['rent_advance_to'])->addDay()) : 0;
        $prorated = (int) round($weekly * $c['prorated_days'] / 7);
        // Round the Short-Term full-stay charge once, then split it across the displayed periods.
        $advance = $shortTerm
            ? (int) round($weekly * ($advanceDays + $c['prorated_days']) / 7) - $prorated
            : (int) round($weekly * $advanceDays / 7);
        $c['rent_advance'] = $this->money($advance);
        $c['prorated_rent'] = $this->money($prorated);
        $c['total_move_in'] = $this->money($this->cents($c['bond'] ?? 0) + $this->cents($c['deposit'] ?? 0) + $advance + $prorated);
        $data['tenancy'] = $t;
        $data['costs'] = $c;
        $data['workflow_version'] = 2;
        // Only the public signing transaction may populate signature evidence.
        $data['tenant_signatures'] = [];
        if (! empty($data['property_id'])) {
            $property = Property::findOrFail($data['property_id']);
            $data['property_address'] = $property->address ?: $property->name;
        }

        return $data;
    }

    private function cents(mixed $value): int
    {
        [$whole, $fraction] = array_pad(explode('.', (string) ($value ?: '0'), 2), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }

    private function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
