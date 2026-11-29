<?php

namespace App\Notifications;

use App\Models\Report;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class ReportActivityNotification extends Notification
{
    use Queueable;

    public function __construct(
        protected Report $report,
        protected string $title,
        protected string $description,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'type' => 'system',
            'title' => $this->title,
            'description' => $this->description,
            'booking_id' => null,
            'report_id' => $this->report->id,
            'action' => null,
        ];
    }
}