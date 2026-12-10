<?php

namespace App\Http\Requests\Calendar;

class UpdateCalendarEventRequest extends StoreCalendarEventRequest
{
    /** Same constraints as Store, but every field is optional (partial update). */
    public function rules(): array
    {
        $rules = parent::rules();
        array_unshift($rules['title'], 'sometimes');
        array_unshift($rules['starts_at'], 'sometimes');

        return $rules;
    }
}
