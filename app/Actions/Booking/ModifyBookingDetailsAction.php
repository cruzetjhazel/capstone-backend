<?php

namespace App\Actions\Booking;

use App\Actions\ActivityLog\LogActivityAction;
use App\Enums\BookingStatus;
use App\Models\Booking;
use Illuminate\Validation\ValidationException;

class ModifyBookingDetailsAction
{
    public function __construct(protected LogActivityAction $activityLogger)
    {
    }

    public function execute(Booking $booking, array $data): Booking
    {
        if (! in_array($booking->status, [BookingStatus::Pending, BookingStatus::Waitlisted], true)) {
            throw ValidationException::withMessages([
                'status' => ['Details can be edited directly only before the photographer accepts. Use "Request change" for an accepted booking.'],
            ]);
        }

        if ($booking->is_custom_package && array_key_exists('guest_count', $data)
            && (int) $data['guest_count'] !== (int) $booking->guest_count) {
            throw ValidationException::withMessages([
                'guest_count' => ['The guest count of a custom package cannot be changed because it affects the price. Cancel and book again if it changed.'],
            ]);
        }

        $booking->update(array_intersect_key($data, array_flip([

            'event_address', 'guest_count', 'special_requests',
        ])));

        $fresh = $booking->fresh();

        $this->activityLogger->execute(
            causer: $fresh->client,
            subject: $fresh,
            action: 'booking.modified',
            description: "Updated details for booking #{$fresh->id}",
        );

        return $fresh;
    }
}