<?php

namespace App\Actions\Booking;

use App\Actions\ActivityLog\LogActivityAction;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\BookingSlotOffer;
use App\Models\User;
use App\Notifications\Booking\BookingAccommodatedNotification;
use App\Services\Photographer\Booking\BookingDeadlineService;
use App\Services\Photographer\Booking\SlotConflictService;
use Illuminate\Support\Facades\DB;

/**
 * A request that held a slot ended (declined, expired, cancelled, moved away, or an earlier offer
 * was declined / lapsed). The OLDEST waitlisted request for that slot is OFFERED the time.
 * The client stays Waitlisted until they accept (then Pending, the photographer decides).
 * Only ONE offer is active per slot. Nobody is offered the time if another request still holds
 * it, if the photographer blocked it, or if the event is less than MIN_HOURS_LEFT away.
 */
class PromoteNextWaitlistedAction
{
    public const WAITLIST_MIN_HOURS = 24;

    public function __construct(
        protected LogActivityAction $activityLogger,
        protected BookingDeadlineService $deadlines,
        protected SlotConflictService $slotConflictService,
    ) {
    }

    public function execute(Booking $freed): ?Booking
    {
        $closed = [];

        $offered = DB::transaction(function () use ($freed, &$closed) {
            User::where('id', $freed->photographer_id)->lockForUpdate()->firstOrFail();

            // Someone else still holds this time: nobody is offered it.
            if ($freed->slotRivals([BookingStatus::Pending, BookingStatus::Confirmed])->isNotEmpty()) {
                return null;
            }

            // Only ONE active offer per slot.
            if ($this->slotConflictService->hasOutstandingOffer($freed)) {
                return null;
            }

            $waiting = $freed->slotRivals([BookingStatus::Waitlisted])
                ->sortBy([['created_at', 'asc'], ['id', 'asc']])
                ->values();

            foreach ($waiting as $candidate) {
                $locked = Booking::whereKey($candidate->id)->lockForUpdate()->first();

                if ($locked === null || $locked->status !== BookingStatus::Waitlisted) {
                    continue;
                }

                $start = $locked->serviceStartsAt();

                if ($start === null || $start->isPast()) {
                    continue;
                }

                if ($start->lessThan(now()->addHours(self::WAITLIST_MIN_HOURS))) {
                    // Too close to the event to answer and pay: close every waiting request for this time.
                    foreach ($waiting as $late) {
                        $lateLocked = Booking::whereKey($late->id)->lockForUpdate()->first();

                        if ($lateLocked && $lateLocked->status === BookingStatus::Waitlisted) {
                            $lateLocked->update([
                                'status' => BookingStatus::Expired,
                                'cancellation_reason' => 'The event is less than 24 hours away, so the waitlist closed.',
                                'hold_expires_at' => null,
                                'superseded_by_booking_id' => null,
                            ]);
                            $closed[] = $lateLocked->fresh();
                        }
                    }

                    return null;
                }

                // This client's own time is held by another request, or blocked: cannot be offered.
                if ($locked->slotRivals([BookingStatus::Pending, BookingStatus::Confirmed])->isNotEmpty()
                    || $locked->conflictsWithBlockedTime()) {
                    continue;
                }

                return $this->startOffer($locked, $freed);
            }

            return null;
        });

        foreach ($closed as $late) {
            $late->client->notify(new \App\Notifications\Booking\BookingClosedTooLateNotification($late));
        }

        if ($offered === null) {
            return null;
        }

        $this->announceOffer($offered, $freed);

        return $offered;
    }

    /** Puts an already locked, Waitlisted booking on offer. The caller holds the photographer lock. */
    public function startOffer(Booking $locked, Booking $freed): Booking
    {
        $deadline = $this->deadlines->slotOfferDeadlineFor($locked);

        $locked->update([
            'hold_expires_at' => $deadline,
            'slot_offered_at' => now(),
            'slot_offer_accepted_at' => null,
            'superseded_by_booking_id' => null,
        ]);

        BookingSlotOffer::create([
            'booking_id' => $locked->id,
            'released_booking_id' => $freed->id,
            'status' => BookingSlotOffer::OFFERED,
            'offered_at' => now(),
            'expires_at' => $deadline,
        ]);

        return $locked->fresh();
    }

    /** Notifies the offered client and logs it. Call after the transaction has committed. */
    public function announceOffer(Booking $offered, Booking $freed): void
    {
        $offered->client->notify(new BookingAccommodatedNotification($offered));

        $this->activityLogger->execute(
            causer: null,
            subject: $offered,
            action: 'booking.slot_offered',
            description: "Booking #{$offered->id} was offered the schedule released by booking #{$freed->id}.",
        );
    }
}