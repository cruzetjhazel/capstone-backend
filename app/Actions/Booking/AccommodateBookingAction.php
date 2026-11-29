<?php

namespace App\Actions\Booking;

use App\Actions\ActivityLog\LogActivityAction;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\User;
use App\Services\Photographer\Booking\SlotConflictService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Accommodate Other Reservation": the photographer manually offers a released schedule to a
 * waitlisted client of their choice. It creates exactly the same offer as the automatic one
 * (client accepts -> Pending -> photographer decides), under the same one-offer-per-slot rule.
 */
class AccommodateBookingAction
{
    public function __construct(
        protected LogActivityAction $activityLogger,
        protected SlotConflictService $slotConflictService,
        protected PromoteNextWaitlistedAction $promoter,
    ) {
    }

    public function execute(Booking $cancelledBooking, Booking $candidate): Booking
    {
        if ($cancelledBooking->status !== BookingStatus::Cancelled) {
            throw ValidationException::withMessages([
                'booking' => ['Only a cancelled booking can have its slot offered to another client.'],
            ]);
        }

        $offered = DB::transaction(function () use ($cancelledBooking, $candidate) {
            User::where('id', $candidate->photographer_id)->lockForUpdate()->firstOrFail();
            $locked = Booking::whereKey($candidate->id)->lockForUpdate()->firstOrFail();

            $isValidCandidate = $cancelledBooking->accommodationCandidates()
                ->where('id', $locked->id)
                ->exists();

            if (! $isValidCandidate) {
                throw ValidationException::withMessages([
                    'candidate_booking_id' => ['This booking is not an eligible candidate for this slot.'],
                ]);
            }

            if ($this->slotConflictService->hasOutstandingOffer($locked)) {
                throw ValidationException::withMessages([
                    'candidate_booking_id' => ['This schedule has already been offered to another client who has not answered yet. Wait until they answer or the offer lapses.'],
                ]);
            }

            if ($locked->slotRivals([BookingStatus::Pending, BookingStatus::Confirmed])->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'candidate_booking_id' => ['Another request currently holds this schedule.'],
                ]);
            }

            if ($locked->conflictsWithBlockedTime()) {
                throw ValidationException::withMessages([
                    'candidate_booking_id' => ['This schedule is blocked on your calendar. Remove the block before offering it.'],
                ]);
            }

            $start = $locked->serviceStartsAt();

            if ($start === null || $start->lessThan(now()->addHours(PromoteNextWaitlistedAction::WAITLIST_MIN_HOURS))) {
                throw ValidationException::withMessages([
                    'candidate_booking_id' => ['This event is less than 24 hours away, so the schedule can no longer be offered.'],
                ]);
            }

            return $this->promoter->startOffer($locked, $cancelledBooking);
        });

        $this->promoter->announceOffer($offered, $cancelledBooking);

        $this->activityLogger->execute(
            causer: $offered->photographer,
            subject: $offered,
            action: 'booking.accommodated',
            description: "Booking #{$offered->id} was offered the schedule released by booking #{$cancelledBooking->id} ({$offered->client->name}) by the photographer.",
        );

        return $offered;
    }
}