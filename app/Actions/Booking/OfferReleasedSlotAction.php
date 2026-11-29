<?php

namespace App\Actions\Booking;

use App\Models\Booking;
use App\Models\BookingSlotOffer;

/**
 * Thin entry points kept for the existing callers. The real work is in PromoteNextWaitlistedAction.
 */
class OfferReleasedSlotAction
{
    /** A waitlisted booking that held an OPEN offer was cancelled: its offer is withdrawn and the slot passes on. */
    public function passOnOffer(Booking $cancelled): void
    {
        if (BookingSlotOffer::closeOpenFor($cancelled, BookingSlotOffer::WITHDRAWN) !== null) {
            app(PromoteNextWaitlistedAction::class)->execute($cancelled);
        }
    }

    public function execute(Booking $released): ?Booking
    {
        return app(PromoteNextWaitlistedAction::class)->execute($released);
    }
}