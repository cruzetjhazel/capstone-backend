<?php

namespace App\Notifications\Booking;

use App\Models\Booking;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Sent to a waitlisted client when the schedule they were waiting for is offered to them
 * (automatically, or by the photographer's "Accommodate Other Reservation"). The client must
 * accept the offer before the deadline; the request then goes to the photographer.
 */
class BookingAccommodatedNotification extends Notification
{
    use Queueable;

    public function __construct(protected Booking $booking)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'booking.accommodated',
            'booking_id' => $this->booking->id,
            'message' => 'The schedule you were waiting for is available. Open your booking and accept the offer before the deadline to send your request to the photographer.',
        ];
    }
}