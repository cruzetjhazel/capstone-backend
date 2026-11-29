<?php

namespace App\Services\Photographer\Booking;

use App\Enums\BookingStatus;
use App\Models\Booking;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

class BookingDeadlineService
{
    /** Photographer has this long to approve/reject a new request (never later than 3 hours before the event). */
    public const DECISION_WINDOW_HOURS = 24;

    /** Short payment window: the event is within 24 hours, or another client is waiting for the slot. */
    public const SHORT_PAYMENT_WINDOW_HOURS = 3;

    /** Client has this long to pay after the request is accepted. */
    public const PAYMENT_WINDOW_HOURS = 24;

    /** An unpaid booking must be settled at least this long before the first session starts. */
    public const PAYMENT_CUTOFF_HOURS = 3;

    /** A waitlisted client offered a released schedule has this long to accept it. */
    public const SLOT_OFFER_WINDOW_HOURS = 12;

    /** Never offer a payment window shorter than this. */
    public const MIN_PAYMENT_WINDOW_MINUTES = 60;

    /** Earliest start across schedule 1 and every additional schedule of a saved booking. */
    public function firstSessionStart(Booking $booking): Carbon
    {
        return $booking->allSchedules()
            ->map(fn ($s) => Carbon::parse(Carbon::parse($s->event_date)->toDateString().' '.$s->start_time))
            ->sortBy(fn (Carbon $c) => $c->timestamp)
            ->first();
    }

    /**
     * Deadline for the photographer to decide on a brand-new request: 48 hours, or the last moment
     * it can still be accepted (payment cutoff + minimum payment window before the event), whichever
     * comes first. A request never waits until it is too late to accept.
     */
    public function decisionDeadlineForRequest(string $eventDate, string $startTime, array $extraSchedules = []): Carbon
    {
        $first = collect([[$eventDate, $startTime]])
            ->concat(collect($extraSchedules)->map(fn ($s) => [$s['event_date'], $s['start_time']]))
            ->map(fn ($p) => Carbon::parse(Carbon::parse($p[0])->toDateString().' '.$p[1]))
            ->sortBy(fn (Carbon $c) => $c->timestamp)
            ->first();

        $lastAcceptable = $first->copy()->subHours(self::PAYMENT_CUTOFF_HOURS);

        $deadline = now()->addHours(self::DECISION_WINDOW_HOURS);

        return $deadline->lessThan($lastAcceptable) ? $deadline : $lastAcceptable;
    }

    /**
     * Deadline for the client to pay after approval/accommodation:
     * min(now + 24h, first session start - 3h). Throws if that leaves
     * less than an hour, i.e. the event is too close to collect a
     * reservation payment.
     */
        /** Same rule for a request that already exists (used when a waitlisted request moves up). */
    public function decisionDeadlineFor(Booking $booking): Carbon
    {
        $lastMoment = $this->firstSessionStart($booking)->copy()->subHours(self::PAYMENT_CUTOFF_HOURS);
        $deadline = now()->addHours(self::DECISION_WINDOW_HOURS);

        return $deadline->lessThan($lastMoment) ? $deadline : $lastMoment;
    }

    /**
     * Client's payment deadline after acceptance: 24 hours, or 3 hours when the event is within
     * 24 hours or another client is waitlisted for the slot. It never ends after the event starts.
     */
    public function paymentDeadline(Booking $booking): Carbon
    {
        $now = now();
        $start = $this->firstSessionStart($booking);

        $short = $start->lessThanOrEqualTo($now->copy()->addHours(self::PAYMENT_WINDOW_HOURS))
            || $booking->slotRivals([BookingStatus::Waitlisted])->isNotEmpty();

        $deadline = $now->copy()->addHours($short ? self::SHORT_PAYMENT_WINDOW_HOURS : self::PAYMENT_WINDOW_HOURS);

        if ($start->lessThan($deadline)) {
            $deadline = $start->copy();
        }

        if ($deadline->lessThan($now->copy()->addMinutes(self::MIN_PAYMENT_WINDOW_MINUTES))) {
            throw ValidationException::withMessages([
                'booking' => ['This event starts too soon to collect a reservation payment, so it cannot be accepted. Please decline the request.'],
            ]);
        }

        return $deadline;
    }
    /** Time the offered waitlisted client has to accept a released schedule. */
    public function slotOfferDeadlineFor(Booking $booking): Carbon
    {
        return now()->addHours(self::SLOT_OFFER_WINDOW_HOURS);
    }
}