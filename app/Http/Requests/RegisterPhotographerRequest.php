<?php

namespace App\Http\Requests;

use App\Rules\UniquePhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;
use App\Actions\Photographer\BuildApplicationChecklistAction;

class RegisterPhotographerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('email')) {
            $this->merge([
                'email' => strtolower(trim((string) $this->input('email'))),
            ]);
        }

        // Older clients send one photographer_type instead of the two classification flags.
        if (! $this->has('is_freelancer') && ! $this->has('is_studio_owner') && $this->has('photographer_type')) {
            $this->merge([
                'is_freelancer' => $this->input('photographer_type') === 'freelancer',
                'is_studio_owner' => $this->input('photographer_type') === 'studio',
            ]);
        }
    }

    public function messages(): array
    {
        return [
            'email.email' => 'Enter a valid email address.',
                        'government_id.max' => 'Government ID: file size must not exceed 2 MB.',
            'selfie_with_id.max' => 'Selfie: file size must not exceed 2 MB.',
            'business_permit.max' => 'Business permit: file size must not exceed 2 MB.',
            'additional_documents.*.max' => 'Additional documents: each file size must not exceed 2 MB.',
            'portfolio_images.*.max' => 'Portfolio images: each file size must not exceed 2 MB.',
            'style.max' => 'You can select up to 6 photography style tags.',
            'profile_photo.max' => 'Profile photo: file size must not exceed 2 MB.',
            'cover_photo.max' => 'Cover photo: file size must not exceed 2 MB.',
            ];
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone_number' => ['required', 'string', 'max:20'],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
            'is_freelancer' => ['required', 'boolean'],
            'is_studio_owner' => ['required', 'boolean'],
            'terms_accepted' => ['required', 'accepted'],
            'email_proof' => ['required', 'string'],

            'business_name' => ['required', 'string', 'max:255'],
            'location' => ['required', 'string', 'max:255'],
            'years_active' => ['required', 'integer', 'min:0', 'max:80'],
            'team_size' => ['nullable', 'integer', 'min:1', 'max:500'],
            'freelance_years_experience' => ['nullable', 'integer', 'min:0', 'max:80'],
            'services' => ['required', 'array', 'min:1'],
            'services.*' => ['string', 'max:100'],
            'other_services' => ['nullable', 'string', 'max:500'],
            'coverage_area' => ['required', Rule::in([
                'bulan_only', 'bulan_nearby', 'anywhere_sorsogon', 'travel_outside_sorsogon', 'travel_outside_bicol',
            ])],
            'shooting_types' => ['required', 'array', 'min:1'],
            'shooting_types.*' => [Rule::in(['indoor', 'outdoor', 'event_coverage', 'drone_aerial', 'hybrid'])],
            'price_min' => ['nullable', 'numeric', 'min:0'],
            'price_max' => ['nullable', 'numeric', 'gte:price_min'],

            'government_id' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:2048'],
            'selfie_with_id' => ['required', 'file', 'mimes:jpg,jpeg,png', 'max:2048'],
            'business_permit' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:2048'],
            'additional_documents' => ['required', 'array', 'min:'.BuildApplicationChecklistAction::ADDITIONAL_MIN, 'max:'.BuildApplicationChecklistAction::ADDITIONAL_MAX],
            'additional_documents.*' => ['file', 'mimes:jpg,jpeg,png,pdf', 'max:2048'],

            'portfolio_images' => ['required', 'array', 'min:'.BuildApplicationChecklistAction::PORTFOLIO_MIN, 'max:'.BuildApplicationChecklistAction::PORTFOLIO_MAX],
            'portfolio_images.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],

            'bio' => ['required', 'string', 'min:'.BuildApplicationChecklistAction::BIO_MIN_LENGTH, 'max:2000'],
            'style' => ['required', 'array', 'min:1', 'max:6'],
            'style.*' => ['string', 'max:255'],
            'facebook' => ['nullable', 'url', 'max:255'],
            'instagram' => ['nullable', 'url', 'max:255'],
            'website' => ['nullable', 'url', 'max:255'],
            'profile_photo' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'cover_photo' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->hasAny(['is_freelancer', 'is_studio_owner'])) {
                return;
            }

            if (! $this->boolean('is_freelancer') && ! $this->boolean('is_studio_owner')) {
                $validator->errors()->add('is_freelancer', 'Select at least one: Freelance Photographer or Studio Owner.');
            }

            if (! filled($this->input('facebook')) && ! filled($this->input('instagram')) && ! filled($this->input('website'))) {
                $validator->errors()->add('facebook', 'Add at least one link: Facebook, Instagram or website.');
            }
        }];
    }
}