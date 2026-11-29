<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PackageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'included_items' => ['sometimes', 'nullable', 'array', 'max:15'],
            'included_items.*.name' => ['required', 'string', 'max:120'],
            'included_items.*.detail' => ['sometimes', 'nullable', 'string', 'max:200'],
            'price' => ['required', 'numeric', 'gt:0', 'max:9999999.99'],

            // Nullable: a fixed package can now be "duration TBD" — e.g. a
            // multi-schedule package (prenup/prep/ceremony/reception) whose
            // individual schedule lengths aren't fixed in advance. See
            // CreateBookingAction, which stops treating this as a hard
            // requirement and instead lets each booked schedule carry (or
            // omit) its own duration.
            'schedule_mode' => ['sometimes', Rule::in(['timed', 'open'])],
            // Required when creating a timed package; optional (informational) for open-ended ones.
            'duration_minutes' => $this->isMethod('post')
                ? ['required_unless:schedule_mode,open', 'nullable', 'integer', 'min:1', 'max:1440']
                : ['sometimes', 'required_unless:schedule_mode,open', 'nullable', 'integer', 'min:1', 'max:1440'],
            'buffer_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:480'],
            'allows_multiple_sessions' => ['sometimes', 'boolean'],
            // Total sessions per booking, including the first. Null = no cap.
            'max_sessions' => ['sometimes', 'nullable', 'integer', 'min:2', 'max:15'],
            // Events this package covers. Empty = any event.
            'event_types' => $this->isMethod('post')
                ? ['required', 'array', 'min:1']
                : ['sometimes', 'required', 'array', 'min:1'],
            'event_types.*' => ['string', Rule::in([
                'wedding', 'birthday', 'prenup', 'graduation', 'portrait',
                'corporate_event', 'product_photography', 'family_event', 'other',
            ])],
        ];
    }
}