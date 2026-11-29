<?php

namespace App\Actions\Booking;

use App\Actions\ActivityLog\LogActivityAction;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\BookingSlotOffer;
use App\Models\User;
use App\Notifications\Booking\SlotOfferAcceptedNotification;
use App\Services\Photographer\Booking\BookingDeadlineService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The offered waitlisted client accepts the released schedule. The booking becomes Pending and the
 * photographer accepts or declines it like a new request. Under the photographer-row then
 * booking-row lock it re-checks that the offer is live, not past its deadline, and that nobody
 * else took (or blocked) the time meanwhile.
 */
class AcceptSlotOfferAction
{
    public function __construct(
        protected LogActivityAction $activityLogger,
        protected BookingDeadlineService $deadlines,
    ) {
    }

    public function execute(Booking $booking): Booking
    {
        $lostSlot = false;

        $fresh = DB::transaction(function () use ($booking, &$lostSlot) {
            User::where('id', $booking->photographer_id)->lockForUpdate()->firstOrFail();
            $locked = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isAwaitingOfferAcceptance()) {
                throw ValidationException::withMessages([
                    'booking' => ['There is no schedule offer waiting for your answer on this booking.'],
                ]);
            }

            if ($locked->hold_expires_at !== null && $locked->hold_expires_at->isPast()) {
                throw ValidationException::withMessages([
                    'booking' => ['The deadline to accept this offer has passed.'],
                ]);
            }

            if ($locked->slotRivals([BookingStatus::Pending, BookingStatus::Confirmed])->isNotEmpty()
                || $locked->conflictsWithBlockedTime()) {
                BookingSlotOffer::closeOpenFor($locked, BookingSlotOffer::WITHDRAWN);
                $locked->update([
                    'hold_expires_at' => null,
                    'slot_offered_at' => null,
                    'slot_offer_accepted_at' => null,
                ]);
                $lostSlot = true;

                return $locked->fresh();
            }

            $locked->update([
                'status' => BookingStatus::Pending,
                'hold_expires_at' => $this->deadlines->decisionDeadlineFor($locked),
                'slot_offered_at' => null,
                'slot_offer_accepted_at' => now(),
                'superseded_by_booking_id' => null,
            ]);
            BookingSlotOffer::markAccepted($locked);

            return $locked->fresh();
        });

        if ($lostSlot) {
            $this->activityLogger->execute(
                causer: $fresh->client,
                subject: $fresh,
                action: 'booking.offer_accept_failed',
                description: "Booking #{$fresh->id} could not accept the offered schedule: the time was taken or blocked first. It stays on the waitlist.",
            );

            throw ValidationException::withMessages([
                'booking' => ['Sorry, this schedule is no longer available. Your booking stays on the waitlist.'],
            ]);
        }

        $fresh->photographer->notify(new SlotOfferAcceptedNotification($fresh));

        $this->activityLogger->execute(
            causer: $fresh->client,
            subject: $fresh,
            action: 'booking.offer_accepted',
            description: "Client accepted the offered schedule for booking #{$fresh->id}; it is now Pending.",
        );

        return $fresh;
    }
}