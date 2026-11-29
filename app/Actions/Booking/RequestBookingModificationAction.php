<?php

namespace App\Actions\Booking;

use App\Actions\ActivityLog\LogActivityAction;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Notifications\Booking\BookingModificationRequestedNotification;
use Illuminate\Validation\ValidationException;

/**
 * The single "Request Change" flow: date/time, venue, guest count and special
 * requests in ONE request. Allowed any time before the service starts.
 * The booking keeps its old terms until the photographer approves.
 */
class RequestBookingModificationAction
{
    public const EDITABLE_FIELDS = ['guest_count', 'event_address', 'special_requests'];
    public const SCHEDULE_FIELDS = ['event_date', 'start_time'];

    public function __construct(
        protected LogActivityAction $activityLogger,
        protected RequestBookingRescheduleAction $reschedule,
    ) {
    }

    public function execute(Booking $booking, array $changes, string $reason): Booking
    {
        if (! $booking->isEligibleForCancellationRequest()) {
            throw ValidationException::withMessages([
                'status' => ['This booking can no longer be changed — the service has already started.'],
            ]);
        }

        if ($booking->hasPendingChangeRequest()) {
            throw ValidationException::withMessages([
                'status' => ['Another request for this booking is still waiting for the photographer\'s answer.'],
            ]);
        }

        // Keep only real changes to the allowed detail fields.
        $clean = [];
        foreach (self::EDITABLE_FIELDS as $field) {
            if (! array_key_exists($field, $changes)) {
                continue;
            }

            $new = $changes[$field];
            if (is_string($new)) {
                $new = trim($new);
                if ($new === '') {
                    $new = null;
                }
            }
            if ($new === null) {
                continue;
            }
            if ($field === 'guest_count') {
                $new = (int) $new;
            }

            if ((string) $new === trim((string) ($booking->{$field} ?? ''))) {
                continue;
            }

            $clean[$field] = $new;
        }

        // Price never changes: a custom package is priced per person, so guest count is locked.
        if (isset($clean['guest_count']) && $booking->is_custom_package) {
            throw ValidationException::withMessages([
                'changes' => ['The guest count of a custom package cannot be changed here because it affects the price. Cancel and book again, or message the photographer.'],
            ]);
        }

        // Date / time change (needs a confirmed booking).
        $currentDate = $booking->event_date->format('Y-m-d');
        $currentStart = substr((string) $booking->start_time, 0, 5);
        $newDate = $changes['event_date'] ?? $currentDate;
        $newStart = $changes['start_time'] ?? $currentStart;

        if ($newDate !== $currentDate || $newStart !== $currentStart) {
            if ($booking->status !== BookingStatus::Confirmed) {
                throw ValidationException::withMessages([
                    'start_time' => ['The date and time can only be changed after the photographer has accepted the booking.'],
                ]);
            }

            if ($booking->schedules()->exists()) {
                throw ValidationException::withMessages([
                    'status' => ['Bookings with more than one session cannot be changed online. Please message the photographer, or cancel and book again.'],
                ]);
            }

            if ($booking->end_time === null) {
                throw ValidationException::withMessages([
                    'status' => ['This booking\'s duration has not been confirmed yet. Please ask the photographer to confirm it first.'],
                ]);
            }

            // Same availability rules as a normal booking (own slot ignored, buffer included).
            if (! in_array($newStart, $this->reschedule->availableSlots($booking, $newDate), true)) {
                throw ValidationException::withMessages([
                    'start_time' => ['This date and time is not available for booking.'],
                ]);
            }

            $clean['event_date'] = $newDate;
            $clean['start_time'] = $newStart;
        }

        if ($clean === []) {
            throw ValidationException::withMessages([
                'changes' => ['Nothing to change — what you entered is the same as the current booking.'],
            ]);
        }

        $booking->update([
            'modification_type' => 'details',
            'modification_reason' => $reason,
            'modification_changes' => $clean,
            'modification_requested_at' => now(),
            'modification_decision' => null,
            'modification_decided_at' => null,
        ]);

        $fresh = $booking->fresh();

        $fresh->photographer->notify(new BookingModificationRequestedNotification($fresh));

        $this->activityLogger->execute(
            causer: $fresh->client,
            subject: $fresh,
            action: 'booking.modification_requested',
            description: "Requested a change to booking #{$fresh->id} — reason: {$reason}",
            metadata: ['changes' => $clean, 'reason' => $reason],
        );

        return $fresh;
    }
}