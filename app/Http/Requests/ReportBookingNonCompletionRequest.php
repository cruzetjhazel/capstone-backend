<?php

namespace App\Http\Requests;

use App\Enums\BookingNonCompletionReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReportBookingNonCompletionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Only a client reports a photographer no-show here. A photographer reports a client
            // who did not attend through Report a Problem.
            'reason' => ['required', Rule::in([BookingNonCompletionReason::PhotographerNoShow->value])],
            'notes' => ['required', 'string', 'min:20', 'max:1000'],
            'evidence' => ['required', 'array', 'min:1', 'max:3'],
            'evidence.*' => ['file', 'mimes:jpg,jpeg,png,pdf', 'max:2048'],
        ];
    }

    public function messages(): array
    {
        return [
            'notes.required' => 'Please describe what happened (at least 20 characters).',
            'notes.min' => 'Please describe what happened (at least 20 characters).',
            'evidence.required' => 'Please attach at least one photo, screenshot or PDF as evidence.',
            'evidence.min' => 'Please attach at least one photo, screenshot or PDF as evidence.',
            'evidence.max' => 'You can attach up to 3 files.',
            'evidence.*.mimes' => 'Evidence must be PNG, JPG, JPEG or PDF files.',
            'evidence.*.max' => 'Each file must be 2 MB or smaller.',
            'evidence.*.uploaded' => 'A file could not be uploaded. Make sure each file is 2 MB or smaller.',
        ];
    }
}