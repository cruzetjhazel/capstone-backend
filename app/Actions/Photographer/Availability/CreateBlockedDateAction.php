<?php

namespace App\Actions\Photographer\Availability;

use App\Enums\BookingStatus;
use App\Models\BlockedDate;
use App\Models\Booking;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateBlockedDateAction
{
    public function execute(User $user, array $data): BlockedDate
    {
        $start = $this->clock($data['start_time'] ?? null);
        $end = $this->clock($data['end_time'] ?? null);

        // Same photographer lock that payments, accepts and offers take, so a block and a
        // payment confirmation can never both succeed for the same time.
        return DB::transaction(function () use ($user, $data, $start, $end) {
            User::where('id', $user->id)->lockForUpdate()->firstOrFail();

            $this->assertNoOverlap($user, $data['date'], $start, $end);
            $this->assertNoConfirmedBooking($user, $data['date'], $start, $end);

            return BlockedDate::create([
                'user_id' => $user->id,
                'date' => $data['date'],
                'start_time' => $start,
                'end_time' => $end,
                'reason' => $data['reason'] ?? null,
            ]);
        });
    }

    /** "16:00:00" and "16:00" must compare equal, so every time is cut to HH:mm first. */
    public function clock(?string $time): ?string
    {
        return $time === null ? null : substr($time, 0, 5);
    }

    public function assertNoOverlap(User $user, string $date, ?string $start, ?string $end, ?int $ignoreId = null): void
    {
        $start = $this->clock($start);
        $end = $this->clock($end);

        if (($start === null) !== ($end === null) || ($start !== null && $end <= $start)) {
            throw ValidationException::withMessages([
                'end_time' => ['The end time must be after the start time.'],
            ]);
        }

        $existing = $user->blockedDates()
            ->where('date', $date)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->get();

        foreach ($existing as $block) {
            // A full-day block always conflicts with any other block on that date.
            if ($start === null || $block->isFullDay()) {
                throw ValidationException::withMessages([
                    'date' => ['This date already has a conflicting blocked period.'],
                ]);
            }

            // Periods that only touch (one ends exactly when the next starts) are allowed.
            if ($start < $this->clock($block->end_time) && $this->clock($block->start_time) < $end) {
                throw ValidationException::withMessages([
                    'start_time' => ['This blocked period overlaps an existing one for this date.'],
                ]);
            }
        }
    }

    /**
     * A block may not cover a CONFIRMED booking (paid or not): the client was already told yes.
     * Pending and Waitlisted requests do not stop a block; the photographer can decline them.
     * A session with an unconfirmed end time counts as occupying its start time.
     */
    public function assertNoConfirmedBooking(User $user, string $date, ?string $start, ?string $end): void
    {
        $from = Carbon::parse($date.' '.($start ?? '00:00'));
        $to = $start === null ? Carbon::parse($date)->addDay() : Carbon::parse($date.' '.$end);

        $dates = [Carbon::parse($date)->subDay()->toDateString(), $date];

        $conflict = Booking::query()
            ->where('photographer_id', $user->id)
            ->where('status', BookingStatus::Confirmed)
            ->where(fn ($q) => $q->whereIn('event_date', $dates)
                ->orWhereHas('schedules', fn ($s) => $s->whereIn('event_date', $dates)))
            ->with('schedules')
            ->get()
            ->contains(fn (Booking $b) => $b->occupiedWindows(false, true)
                ->contains(fn ($w) => $w['start']->lt($to) && $w['end']->gt($from)));

        if ($conflict) {
            throw ValidationException::withMessages([
                'date' => ['This time overlaps a confirmed booking. Cancel or reschedule that booking first.'],
            ]);
        }
    }
}