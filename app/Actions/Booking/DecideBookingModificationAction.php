<?php

namespace App\Actions\Booking;

use App\Actions\ActivityLog\LogActivityAction;
use App\Enums\BookingPaymentStatus;
use App\Enums\BookingStatus;
use App\Enums\CancellationDecision;
use App\Models\Booking;
use App\Notifications\Booking\BookingModificationDecidedNotification;
use App\Services\Photographer\AvailabilityService;
use App\Services\Photographer\Booking\BookingDeadlineService;
use App\Services\Photographer\Booking\SlotConflictService;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

class DecideBookingModificationAction
{
    public function __construct(
        protected LogActivityAction $activityLogger,
        protected AvailabilityService $availabilityService,
        protected BookingDeadlineService $deadlines,
        protected SlotConflictService $conflicts,
        protected PromoteNextWaitlistedAction $promote,
    ) {
    }

    public function execute(Booking $booking, CancellationDecision $decision): Booking
    {
        if (! $booking->hasPendingModificationRequest()) {
            throw ValidationException::withMessages([
                'status' => ['There is no pending change request for this booking.'],
            ]);
        }

        $freed = null;        // copy of the booking at its OLD slot
        $history = null;

        if ($decision === CancellationDecision::Approved) {
            if (! $booking->isEligibleForCancellationRequest()) {
                throw ValidationException::withMessages([
                    'status' => ['This booking can no longer be changed — it is no longer active or the service has already started.'],
                ]);
            }

            $changes = array_intersect_key(
                $booking->modification_changes ?? [],
                array_flip(array_merge(
                    RequestBookingModificationAction::EDITABLE_FIELDS,
                    RequestBookingModificationAction::SCHEDULE_FIELDS
                ))
            );

            if (isset($changes['event_date']) || isset($changes['start_time'])) {
                $newDate = $changes['event_date'] ?? $booking->event_date->format('Y-m-d');
                $newStart = $changes['start_time'] ?? substr((string) $booking->start_time, 0, 5);
                $coverage = (int) Carbon::parse($booking->start_time)->diffInMinutes(Carbon::parse($booking->end_time));

                // Re-check now: someone may have booked that slot since the request.
                $slots = $this->availabilityService->getAvailableStartTimes(
                    $booking->photographer,
                    $newDate,
                    $coverage + $booking->bufferMinutes(),
                    $booking->id
                );

                if (! in_array($newStart, $slots, true)) {
                    throw ValidationException::withMessages([
                        'start_time' => ['That slot is no longer available — decline this request and ask the client to pick another time.'],
                    ]);
                }

                $freed = clone $booking;
                $history = [
                    'original_event_date' => $booking->event_date->format('Y-m-d'),
                    'original_start_time' => substr((string) $booking->start_time, 0, 5),
                    'original_end_time' => $booking->end_time ? substr((string) $booking->end_time, 0, 5) : null,
                ];

                $booking->event_date = $newDate;
                $booking->start_time = $newStart;
                $booking->end_time = Carbon::parse($newStart)->addMinutes($coverage)->format('H:i');
                $booking->rescheduled_at = now();

                if ($booking->status === BookingStatus::Confirmed && $booking->payment_status === BookingPaymentStatus::Pending) {
                    $booking->hold_expires_at = $this->deadlines->paymentDeadline($booking);
                }
            }

            unset($changes['event_date'], $changes['start_time']);
            if ($changes !== []) {
                $booking->forceFill($changes);
            }
        }

        $booking->modification_decision = $decision;
        $booking->modification_decided_at = now();
        $booking->save();

        $fresh = $booking->fresh();

        if ($history !== null) {
            $fresh->reschedules()->create($history + [
                'type' => 'standard',
                'new_event_date' => $fresh->event_date->format('Y-m-d'),
                'new_start_time' => substr((string) $fresh->start_time, 0, 5),
                'new_end_time' => $fresh->end_time ? substr((string) $fresh->end_time, 0, 5) : null,
                'reason' => $booking->modification_reason,
                'requested_by' => $booking->client_id,
                'approved_by' => $booking->photographer_id,
                'requested_at' => $booking->modification_requested_at,
                'decided_at' => $booking->modification_decided_at,
            ]);

            // New slot: if already paid, other accepted bookings for it go to the waitlist.
            if ($fresh->isPaymentSettled()) {
                $this->conflicts->waitlistConflictingBookings($fresh);
            }

            // Old slot is free: move the next waitlisted request up.
            $this->promote->execute($freed);
        }

        $fresh->client->notify(new BookingModificationDecidedNotification($fresh, $decision));

        $this->activityLogger->execute(
            causer: $fresh->photographer,
            subject: $fresh,
            action: $decision === CancellationDecision::Approved ? 'booking.modification_approved' : 'booking.modification_rejected',
            description: $decision === CancellationDecision::Approved
                ? "Approved the change request for booking #{$fresh->id}"
                : "Declined the change request for booking #{$fresh->id}",
            metadata: ['changes' => $fresh->modification_changes, 'reason' => $fresh->modification_reason],
        );

        return $fresh;
    }
}