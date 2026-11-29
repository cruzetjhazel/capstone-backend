<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DisputeBookingNonCompletionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:20', 'max:1000'],
            'evidence' => ['required', 'array', 'min:1', 'max:3'],
            'evidence.*' => ['file', 'mimes:jpg,jpeg,png,pdf', 'max:2048'],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Please explain your side (at least 20 characters).',
            'reason.min' => 'Please explain your side (at least 20 characters).',
            'evidence.required' => 'Please attach at least one photo, screenshot or PDF as evidence.',
            'evidence.min' => 'Please attach at least one photo, screenshot or PDF as evidence.',
            'evidence.max' => 'You can attach up to 3 files.',
            'evidence.*.mimes' => 'Evidence must be PNG, JPG, JPEG or PDF files.',
            'evidence.*.max' => 'Each file must be 2 MB or smaller.',
            'evidence.*.uploaded' => 'A file could not be uploaded. Make sure each file is 2 MB or smaller.',
        ];
    }
}