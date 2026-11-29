<?php

namespace App\Actions\Booking;

use App\Actions\ActivityLog\LogActivityAction;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\BookingSlotOffer;
use App\Models\User;
use App\Notifications\Booking\SlotOfferEndedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The offered waitlisted client turns the schedule down. Their request is Cancelled (any submitted
 * payment record is left untouched) and the schedule is offered to the next waitlisted client.
 */
class DeclineSlotOfferAction
{
    public function __construct(protected LogActivityAction $activityLogger)
    {
    }

    public function execute(Booking $booking): Booking
    {
        $fresh = DB::transaction(function () use ($booking) {
            User::where('id', $booking->photographer_id)->lockForUpdate()->firstOrFail();
            $locked = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isAwaitingOfferAcceptance()) {
                throw ValidationException::withMessages([
                    'booking' => ['There is no schedule offer to decline for this booking.'],
                ]);
            }

            $locked->update([
                'status' => BookingStatus::Cancelled,
                'cancellation_reason' => 'The client declined the schedule offered from the waitlist.',
                'cancelled_by' => 'client',
                'hold_expires_at' => null,
                'slot_offered_at' => null,
                'slot_offer_accepted_at' => null,
                'superseded_by_booking_id' => null,
            ]);
            BookingSlotOffer::closeOpenFor($locked, BookingSlotOffer::DECLINED);

            return $locked->fresh();
        });

        $fresh->photographer->notify(new SlotOfferEndedNotification(
            $fresh,
            'declined',
            "{$fresh->client->name} declined the offered schedule for booking #{$fresh->id}. The schedule is offered to the next waitlisted client, if any."
        ));

        $this->activityLogger->execute(
            causer: $fresh->client,
            subject: $fresh,
            action: 'booking.offer_declined',
            description: "Client declined the offered schedule for booking #{$fresh->id}; the booking was cancelled.",
        );

        app(PromoteNextWaitlistedAction::class)->execute($fresh);

        return $fresh;
    }
}