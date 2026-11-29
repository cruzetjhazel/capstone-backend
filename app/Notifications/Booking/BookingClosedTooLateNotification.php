<?php

namespace App\Notifications\Booking;

use App\Models\Booking;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Sent to a waitlisted client whose slot became free too close to the event
 * for the photographer to answer and the client to pay.
 */
class BookingClosedTooLateNotification extends Notification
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
            'type' => 'booking.closed_too_late',
            'booking_id' => $this->booking->id,
            'message' => 'Your waitlisted request was closed because the event is now less than 24 hours away. You can send a new request if you still want it.',
        ];
    }
}