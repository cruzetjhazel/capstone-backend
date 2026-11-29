<?php

namespace App\Actions\Photographer;

use App\Enums\AccountStatus;
use App\Enums\AccountType;
use App\Enums\PhotographerApplicationStatus;
use App\Enums\PhotographerType;
use App\Models\PhotographerApplication;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class RegisterPhotographerAction
{
    /**
     * Creates everything in one go: a VERIFIED account, the application with its
     * documents, the profile and portfolio, then submits it for admin review.
     * The email must already be proven (see RegistrationEmailVerifier).
     */
    public function execute(array $data): User
    {
        $userId = null;

        try {
            return DB::transaction(function () use ($data, &$userId) {
                $user = new User([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'phone_number' => $data['phone_number'] ?? null,
                    'password' => $data['password'],
                    'account_type' => AccountType::Photographer,
                    'account_status' => AccountStatus::Active,
                    'terms_accepted_at' => now(),
                ]);
                $user->forceFill(['email_verified_at' => now()])->save();
                $userId = $user->id;

                $application = PhotographerApplication::create([
                    'user_id' => $user->id,
                    'photographer_type' => ($data['is_studio_owner'] ?? false) ? PhotographerType::Studio : PhotographerType::Freelancer,
                    'is_freelancer' => (bool) ($data['is_freelancer'] ?? false),
                    'is_studio_owner' => (bool) ($data['is_studio_owner'] ?? false),
                    'status' => PhotographerApplicationStatus::Draft,
                ]);

                $application = app(UpdatePhotographerApplicationAction::class)->execute($application, $data, [
                    'government_id' => $data['government_id'] ?? null,
                    'selfie_with_id' => $data['selfie_with_id'] ?? null,
                    'business_permit' => $data['business_permit'] ?? null,
                    'additional_documents' => $data['additional_documents'] ?? [],
                ]);

                app(CreatePhotographerProfileAction::class)->execute($user, $data, [
                    'profile_photo' => $data['profile_photo'] ?? null,
                    'cover_photo' => $data['cover_photo'] ?? null,
                ]);

                foreach ($data['portfolio_images'] ?? [] as $image) {
                    app(UploadPortfolioImageAction::class)->execute($user, $image);
                }

                // Moves it to Pending Review and notifies the admins.
                app(SubmitPhotographerApplicationAction::class)->execute($application->fresh());

                return $user->load('photographerApplication');
            });
        } catch (\Throwable $e) {
            // The database rolled back; remove any files already written for this attempt.
            if ($userId) {
                Storage::disk('local')->deleteDirectory("verification-documents/{$userId}");
                Storage::disk('public')->deleteDirectory("photographers/{$userId}");
                Storage::disk('public')->deleteDirectory("portfolio/{$userId}");
            }

            throw $e;
        }
    }
}