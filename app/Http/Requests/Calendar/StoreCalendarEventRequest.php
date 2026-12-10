<?php

namespace App\Http\Requests\Calendar;

use App\Models\CalendarEvent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StoreCalendarEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // route behind portal:accommodation
    }

    public function rules(): array
    {
        $dateRule = $this->input('time_zone') === CalendarEvent::TIME_ZONE
            ? 'date_format:'.$this->localFormat()
            : 'date';
        $event = $this->route('event');
        $existing = $event instanceof CalendarEvent && $this->has('property_ids')
            ? $event->properties()->pluck('accommodation_properties.id')->push($event->property_id)->filter()->all()
            : [];

        return [
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'starts_at' => ['required', $dateRule],
            'ends_at' => ['nullable', $dateRule],
            'time_zone' => ['sometimes', Rule::in([CalendarEvent::TIME_ZONE])],
            'is_all_day' => ['boolean'],
            'location' => ['nullable', 'string', 'max:300'],
            'property_id' => ['nullable', Rule::exists('accommodation_properties', 'id')->where('is_active', true)],
            'property_ids' => ['sometimes', 'array', 'list'],
            'property_ids.*' => ['required', 'integer', 'distinct', Rule::exists('accommodation_properties', 'id')
                ->where(fn ($query) => $query->where(fn ($allowed) => $allowed->where('is_active', true)->orWhereIn('id', $existing)))],
            'color_hex' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
        ];
    }

    public function eventData(): array
    {
        $data = Arr::except($this->validated(), ['property_ids', 'time_zone']);
        if ($this->input('time_zone') === CalendarEvent::TIME_ZONE) {
            $format = $this->localFormat();
            foreach (['starts_at', 'ends_at'] as $field) {
                if (! isset($data[$field])) {
                    continue;
                }
                $local = Carbon::createFromFormat('!'.$format, $data[$field], CalendarEvent::TIME_ZONE);
                if (! $local || $local->format($format) !== $data[$field]) {
                    throw ValidationException::withMessages([$field => 'Choose a valid date and time in New Zealand.']);
                }
                $data[$field] = $local->utc()->toDateTimeString();
            }
        }

        return $data;
    }

    private function localFormat(): string
    {
        return $this->boolean('is_all_day') ? 'Y-m-d' : 'Y-m-d\TH:i';
    }
}
