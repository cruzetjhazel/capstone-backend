<?php

namespace App\Actions\Payment;

use App\Actions\ActivityLog\LogActivityAction;
use App\Enums\BookingPaymentStatus;
use App\Enums\BookingStatus;
use App\Enums\PaymentMatchingStatus;
use App\Enums\PaymentPlan;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use App\Services\Photographer\Booking\SlotConflictService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * §8.11 Manual Payment Review — used when automatic matching fails but the
 * Photographer confirms the payment was genuinely received.
 */
class ManuallyVerifyPaymentAction
{
    public function __construct(
        protected LogActivityAction $activityLogger,
        protected SlotConflictService $slotConflictService,
    ) {
    }

    public function execute(Payment $payment, User $verifier, ?string $notes): Payment
    {
        if (! $payment->isAwaitingManualReview()) {
            throw ValidationException::withMessages([
                'payment' => ['Only payments awaiting photographer confirmation can be verified.'],
            ]);
        }

        // Re-check duplicate-reference protection (see SubmitPaymentAction) —
        // another booking may have successfully used this same reference
        // number in the time between this payment being submitted and now.
        $alreadyUsedElsewhere = Payment::query()
            ->where('reference_number', $payment->reference_number)
            ->where('id', '!=', $payment->id)
            ->whereIn('matching_status', [PaymentMatchingStatus::Matched, PaymentMatchingStatus::ManuallyVerified])
            ->exists();

        if ($alreadyUsedElsewhere) {
            throw ValidationException::withMessages([
                'payment' => ['This GCash reference number has already been used to verify a different payment. Please investigate before verifying.'],
            ]);
        }

        $booking = $payment->booking;
        $plan = $payment->plan;

        // Same atomicity requirement as SubmitPaymentAction's auto-match
        // path: confirming payment claims the slot, so lock + re-check +
        // release rivals must happen together. Unlike the auto-match path,
        // a manual verification is a deliberate human decision, so if this
        // slot was already won by another confirmed+paid booking in the
        // meantime, we surface that to the photographer as an error rather
        // than silently downgrading it — they need to know before deciding
        // how to handle this client's money.
                DB::transaction(function () use ($booking, $payment, $plan, $verifier, $notes) {
            User::where('id', $booking->photographer_id)->lockForUpdate()->firstOrFail();

            // Re-read both rows under the lock, so a double-click, a second tab or a
            // simultaneous cancellation approval can never apply this payment twice
            // or confirm a booking that is no longer active.
            $lockedPayment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if (! $lockedPayment->isAwaitingManualReview()) {
                throw ValidationException::withMessages([
                    'payment' => ['This payment has already been reviewed.'],
                ]);
            }

            $lockedBooking = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
            if (! in_array($lockedBooking->status, [BookingStatus::Confirmed, BookingStatus::Waitlisted], true)) {
                throw ValidationException::withMessages([
                    'payment' => ['This booking is no longer active, so the payment was NOT applied. Please settle it with the client directly.'],
                ]);
            }

            // Throws if another booking already holds an overlapping paid slot.
            $this->slotConflictService->assertNoPaidConflict($lockedBooking);

            // A waitlisted booking can only be confirmed once no other booking holds the time.
            if ($lockedBooking->status === BookingStatus::Waitlisted
                && $this->slotConflictService->findSlotHolder($lockedBooking) !== null) {
                throw ValidationException::withMessages([
                    'payment' => ['Another booking currently holds this time, so this payment was NOT applied. The booking stays on the waitlist. Please settle the payment with the client directly.'],
                ]);
            }

            $lockedBooking->update([
                'payment_status' => $plan === PaymentPlan::Full
                    ? BookingPaymentStatus::FullyPaid
                    : BookingPaymentStatus::PartiallyPaid,
                'status' => BookingStatus::Confirmed,
                'superseded_by_booking_id' => null,
            ]);

            $lockedPayment->update([
                'matching_status' => PaymentMatchingStatus::ManuallyVerified,
                'verified_by' => $verifier->id,
                'verified_at' => now(),
                'verification_action' => 'verified',
                'verification_notes' => $notes,
            ]);

            // Other accepted bookings for this slot go to the waitlist (never cancelled).
                \App\Models\BookingSlotOffer::closeOpenFor($lockedBooking, \App\Models\BookingSlotOffer::ACCEPTED);
    $this->slotConflictService->waitlistConflictingBookings($lockedBooking->fresh());
        });

        $freshBooking = $booking->fresh();
        $freshPayment = $payment->fresh();

        $freshBooking->client->notify(new \App\Notifications\Payment\PaymentManuallyVerifiedNotification($freshPayment));
        $freshBooking->client->notify(new \App\Notifications\Booking\BookingConfirmedNotification($freshBooking));
        $freshBooking->photographer->notify(new \App\Notifications\Booking\BookingConfirmedNotification($freshBooking));

        if ($plan === PaymentPlan::Full) {
            $freshBooking->client->notify(new \App\Notifications\Payment\FullPaymentCompletedNotification($freshBooking));
            $freshBooking->photographer->notify(new \App\Notifications\Payment\FullPaymentCompletedNotification($freshBooking));
        } else {
            $freshBooking->client->notify(new \App\Notifications\Payment\RemainingBalanceNotification($freshBooking));
        }

        $this->activityLogger->execute(
            causer: $verifier,
            subject: $freshPayment,
            action: 'payment.manually_verified',
            description: "Manually verified payment for booking #{$freshBooking->id}",
            metadata: array_filter(['notes' => $notes]),
        );

        return $payment->fresh();
    }
}