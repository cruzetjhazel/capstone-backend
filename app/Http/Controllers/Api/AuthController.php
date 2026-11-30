<?php

namespace App\Http\Controllers\Api;

use App\Actions\Auth\RegisterClientAction;
use App\Enums\AccountStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterClientRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Rules\UniquePhoneNumber;
use App\Traits\ApiResponses;
use Illuminate\Http\Request;
use App\Services\Photographer\Auth\RegistrationEmailVerifier;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use App\Notifications\RegistrationAttemptNotification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use App\Actions\Photographer\RegisterPhotographerAction;
use App\Http\Requests\RegisterPhotographerRequest;
use App\Notifications\RegistrationCodeNotification;
use Illuminate\Support\Facades\Notification;

class AuthController extends Controller
{
    use ApiResponses;

    public function register(RegisterClientRequest $request, RegisterClientAction $action)
    {
        return $this->registerWithGenericResponse(
            $request->validated(),
            fn (array $data) => $action->execute($data)
        );
    }

    private const LOGIN_FAILS_PER_LOCKOUT = 5;
    private const LOGIN_LOCKOUT_SECONDS = [60, 300, 900];

    /** Counts a wrong password; after every 5th one, starts the next lockout (1, 5, then 15 minutes). */
    private function recordFailedLogin(string $failsKey, string $lockKey): void
    {
        $fails = (int) Cache::get($failsKey, 0) + 1;
        Cache::put($failsKey, $fails, now()->addDay());

        if ($fails % self::LOGIN_FAILS_PER_LOCKOUT === 0) {
            $step = min(intdiv($fails, self::LOGIN_FAILS_PER_LOCKOUT), count(self::LOGIN_LOCKOUT_SECONDS)) - 1;
            Cache::put($lockKey, now()->getTimestamp() + self::LOGIN_LOCKOUT_SECONDS[$step], now()->addDay());
        }
    }

    public function login(LoginRequest $request)
    {
        $email = strtolower(trim((string) $request->validated('email')));
        $failsKey = "login-fails:{$email}";
        $lockKey = "login-locked-until:{$email}";

        // Fixed lockout after every 5th wrong password: 1, then 5, then 15 minutes (stays at 15).
        $lockedUntil = (int) Cache::get($lockKey, 0);
        if ($lockedUntil > now()->getTimestamp()) {
            $retryAfter = $lockedUntil - now()->getTimestamp();
            $message = "Too many login attempts. Please try again in {$retryAfter} seconds.";

            return response()->json([
                'success' => false,
                'message' => $message,
                'errors' => ['email' => [$message]],
                'retry_after' => $retryAfter,
            ], 429)->header('Retry-After', $retryAfter);
        }

        $user = User::where('email', $request->validated('email'))->first();

        if (! $user) {
            Hash::make(Str::random(16)); // keeps response time the same for unknown emails
        }

        if (! $user || ! Hash::check($request->validated('password'), $user->password)) {
                        $this->recordFailedLogin($failsKey, $lockKey);

            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        // Correct password: reset the counter.
        Cache::forget($failsKey);
        Cache::forget($lockKey);

        if ($user->account_status !== AccountStatus::Active) {
            $iso = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->toIso8601String() : null;
            $appeal = $user->account_status === AccountStatus::Suspended
                ? \App\Models\SuspensionAppeal::where('user_id', $user->id)
                    ->when($user->suspended_at, fn ($q) => $q->where('created_at', '>=', $user->suspended_at))
                    ->latest('id')->first()
                : null;

            return response()->json([
                'success' => false,
                'message' => 'This account is not active.',
                'errors' => ['email' => ['This account is not active.']],
                'account' => [
                    'status' => $user->account_status->value,
                    'reason' => $user->account_status === AccountStatus::Suspended ? $user->suspension_reason : null,
                    'suspended_at' => $iso($user->suspended_at),
                    'deactivated_at' => $iso($user->deactivated_at),
                    'appeal' => $appeal ? [
                        'status' => $appeal->status,
                        'submitted_at' => $appeal->created_at?->toIso8601String(),
                        'admin_response' => $appeal->admin_response,
                    ] : null,
                ],
            ], 422);
        }

        $token = $user->createToken('api')->plainTextToken;

        return $this->success(
            ['user' => new UserResource($user), 'token' => $token],
            'Logged in successfully.'
        );
    }

        /**
     * A user reactivating an account they deactivated themselves.
     * Requires the correct password. Suspended accounts can never use this.
     */
    public function reactivate(LoginRequest $request)
    {
        $user = User::where('email', $request->validated('email'))->first();

        if (! $user || ! Hash::check($request->validated('password'), $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if ($user->account_status !== AccountStatus::Deactivated) {
            throw ValidationException::withMessages([
                'email' => ['This account is not active.'],
            ]);
        }

        $user->account_status = AccountStatus::Active;
        $user->reactivated_at = now();
        $user->save();

        app(\App\Actions\ActivityLog\LogActivityAction::class)->execute(
            causer: $user,
            subject: $user,
            action: 'account.reactivated',
            description: 'Reactivated their own account',
        );

        return $this->success(null, 'Account reactivated. You can now log in.');
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return $this->success(null, 'Logged out successfully.');
    }

    public function me(Request $request)
    {
        return $this->success(new UserResource($request->user()));
    }

    /**
     * Opened from the link in the verification email (signed URL, no login needed).
     * Always ends in a redirect to the React app.
     */
    public function verifyEmail(Request $request, $id, $hash)
    {
        $frontend = rtrim(config('frontend.url'), '/');

        if (! $request->hasValidSignature()) {
            return redirect("{$frontend}/email-verified?status=expired");
        }

        $user = User::find($id);

        if (! $user || ! hash_equals(sha1($user->getEmailForVerification()), (string) $hash)) {
            return redirect("{$frontend}/email-verified?status=invalid");
        }

        // Already verified (for example an older link): nothing to do.
        if ($user->hasVerifiedEmail()) {
            return redirect("{$frontend}/email-verified?status=success");
        }

        // The link carries a one-time value that is replaced whenever a new email is
        // sent, so only the newest link works, and it works once.
        $claimed = User::whereKey($user->id)
            ->whereNull('email_verified_at')
            ->where('email_verification_nonce', hash('sha256', (string) $request->query('n', '')))
            ->update(['email_verified_at' => now(), 'email_verification_nonce' => null]);

        if (! $claimed) {
            return redirect("{$frontend}/email-verified?status=invalid");
        }

        event(new \Illuminate\Auth\Events\Verified($user->fresh()));

        return redirect("{$frontend}/email-verified?status=success");
    }

    public function resendVerification(Request $request)
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return $this->success(null, 'Your email is already verified.');
        }

        // 1 email per minute and 5 per hour for each account.
        $limits = ["verify-resend-min:{$user->id}" => 1, "verify-resend-hour:{$user->id}" => 5];
        $retryAfter = 0;
        foreach ($limits as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $retryAfter = max($retryAfter, RateLimiter::availableIn($key));
            }
        }

        if ($retryAfter > 0) {
            $wait = $retryAfter > 120 ? ceil($retryAfter / 60).' minutes' : "{$retryAfter} seconds";
            $message = "Please wait {$wait} before requesting another email.";

            return response()->json([
                'success' => false,
                'message' => $message,
                'errors' => ['email' => [$message]],
                'retry_after' => $retryAfter,
            ], 429)->header('Retry-After', $retryAfter);
        }

        RateLimiter::hit("verify-resend-min:{$user->id}", 60);
        RateLimiter::hit("verify-resend-hour:{$user->id}", 3600);

        try {
            $user->sendEmailVerificationNotification();
        } catch (\Throwable $e) {
            report($e);

            return $this->error("We couldn't send the email. Please try again in a moment.", 503);
        }

        return $this->success(null, 'Verification email sent.');
    }

    private function sendVerificationEmail(User $user): void
    {
        try {
            $user->sendEmailVerificationNotification();
        } catch (\Throwable $e) {
            report($e); // signup must not fail just because the mail failed
        }
    }

    private const GENERIC_REGISTRATION_MESSAGE =
        'Thank you for registering! If your registration can proceed, check your email for the next steps.';

    /**
     * Same 202 response whether the account was created, the email already exists, or
     * the phone number is taken, so the form can't be used to find out who is
     * registered. No token is issued: the user must verify and sign in.
     */
    private function registerWithGenericResponse(array $data, callable $create)
    {
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $phone = $data['phone_number'] ?? null;

        $emailTaken = User::whereRaw('LOWER(email) = ?', [$email])->exists();
        $phoneTaken = ! $emailTaken && filled($phone) && UniquePhoneNumber::exists((string) $phone);

        if ($emailTaken || $phoneTaken) {
            Hash::make(Str::random(16)); // same cost as creating an account

            if ($emailTaken) {
                $this->scheduleDuplicateNotice($email);
            }
            // A taken phone number gets no email: it would reveal that the number is registered.
        } else {
            try {
                $user = $create($data);
                // Sent after the response so timing doesn't differ between the cases.
                app()->terminating(fn () => $this->sendVerificationEmail($user));
            } catch (UniqueConstraintViolationException $e) {
                // Lost a race with another request for the same email or phone: treat as a duplicate.
            }
        }

        return $this->success(null, self::GENERIC_REGISTRATION_MESSAGE, 202);
    }

    private function scheduleDuplicateNotice(string $email): void
    {
        $key = sha1($email);

        // At most 1 notice per hour and 3 per day for any one address.
        if (RateLimiter::tooManyAttempts("dup-reg-hour:{$key}", 1) || RateLimiter::tooManyAttempts("dup-reg-day:{$key}", 3)) {
            return;
        }
        RateLimiter::hit("dup-reg-hour:{$key}", 3600);
        RateLimiter::hit("dup-reg-day:{$key}", 86400);

        $owner = User::whereRaw('LOWER(email) = ?', [$email])->first();
        if (! $owner) {
            return;
        }

        app()->terminating(function () use ($owner) {
            try {
                $owner->notify(new RegistrationAttemptNotification());
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }
    private const PHOTOGRAPHER_REGISTRATION_MESSAGE =
        'Thank you for applying! If your application can proceed, you can sign in to track its status.';

    /**
     * Step 1 of photographer registration: email a 6-digit code. The answer is the same
     * whether or not the email is registered; a registered owner gets the usual
     * "someone tried to register" notice instead of a code.
     */
    public function sendPhotographerCode(Request $request, RegistrationEmailVerifier $verifier)
    {
        $email = strtolower(trim((string) $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ])['email']));

        // 1 code per minute and 5 per hour for any one address.
        $hash = sha1($email);
        $limits = ["reg-code-min:{$hash}" => 1, "reg-code-hour:{$hash}" => 5];
        $retryAfter = 0;
        foreach ($limits as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $retryAfter = max($retryAfter, RateLimiter::availableIn($key));
            }
        }
        if ($retryAfter > 0) {
            $wait = $retryAfter > 120 ? ceil($retryAfter / 60).' minutes' : "{$retryAfter} seconds";
            $message = "Please wait {$wait} before requesting another code.";

            return response()->json([
                'success' => false,
                'message' => $message,
                'errors' => ['email' => [$message]],
                'retry_after' => $retryAfter,
            ], 429)->header('Retry-After', $retryAfter);
        }
        RateLimiter::hit("reg-code-min:{$hash}", 60);
        RateLimiter::hit("reg-code-hour:{$hash}", 3600);

        if (User::whereRaw('LOWER(email) = ?', [$email])->exists()) {
            Hash::make(Str::random(16)); // same cost as issuing a code
            $this->scheduleDuplicateNotice($email);
        } else {
            $code = $verifier->issueCode($email);
            app()->terminating(function () use ($email, $code) {
                try {
                    Notification::route('mail', $email)->notify(new RegistrationCodeNotification($code));
                } catch (\Throwable $e) {
                    report($e);
                }
            });
        }

        return $this->success(null, 'If this email can be used, we sent a 6-digit code to it.', 202);
    }

    public function verifyPhotographerCode(Request $request, RegistrationEmailVerifier $verifier)
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'code' => ['required', 'digits:6'],
        ]);

        $proof = $verifier->checkCode($data['email'], $data['code']);

        if (! $proof) {
            return $this->error('That code is invalid or has expired. Request a new one.', 422);
        }

        return $this->success(['email_proof' => $proof], 'Email verified.');
    }

    public function registerPhotographer(RegisterPhotographerRequest $request, RegisterPhotographerAction $action, RegistrationEmailVerifier $verifier)
    {
        $data = $request->validated();
        $email = strtolower(trim((string) $data['email']));
        $phone = $data['phone_number'] ?? null;

        if (! $verifier->proofIsValid($email, $data['email_proof'] ?? null)) {
            return $this->error('Your email verification has expired. Please verify your email again.', 422);
        }

        $taken = User::whereRaw('LOWER(email) = ?', [$email])->exists()
            || (filled($phone) && UniquePhoneNumber::exists((string) $phone));

        $skipReason = null;

        if ($taken) {
            Hash::make(Str::random(16)); // same cost as creating an account
            $skipReason = 'email or phone already taken (phone: '.$phone.')';
        } else {
            try {
                $action->execute($data);
                $verifier->forgetProof($email);
            } catch (UniqueConstraintViolationException $e) {
                report($e);
                $skipReason = 'unique constraint: '.$e->getMessage();
            }
        }

        // TEMPORARY DEBUG: remove after diagnosing.
        if ($skipReason && config('app.debug')) {
            return $this->error('DEBUG: '.$skipReason, 422);
        }

        // Same answer whether or not the account was created, so nothing is revealed.
        return $this->success(null, self::PHOTOGRAPHER_REGISTRATION_MESSAGE, 202);
    }

    private function registerAndSignIn(array $data, callable $create)
    {
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $phone = $data['phone_number'] ?? null;

        if (User::whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages(['email' => ['This email is already registered. Try signing in instead.']]);
        }
        if (filled($phone) && UniquePhoneNumber::exists((string) $phone)) {
            throw ValidationException::withMessages(['phone_number' => ['This phone number is already registered.']]);
        }

        try {
            $user = $create($data);
        } catch (UniqueConstraintViolationException $e) {
            throw ValidationException::withMessages(['email' => ['This email or phone number is already registered.']]);
        }

        app()->terminating(fn () => $this->sendVerificationEmail($user));

        return $this->success(
            ['user' => new UserResource($user), 'token' => $user->createToken('api')->plainTextToken],
            'Account created. Check your email to verify it.',
            201
        );
    }
}