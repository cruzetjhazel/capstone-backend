<?php

namespace App\Notifications\Booking;

use App\Models\Booking;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class BookingMovedUpNotification extends Notification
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
            'type' => 'booking.moved_up',
            'booking_id' => $this->booking->id,
            'message' => "The schedule you requested for {$this->booking->event_date->format('Y-m-d')} is free again. Your request moved up and is now waiting for the photographer's answer.",
        ];
    }
}