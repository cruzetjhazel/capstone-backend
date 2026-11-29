<?php

namespace App\Actions\Booking;

use App\Actions\ActivityLog\LogActivityAction;
use App\Enums\BookingStatus;
use App\Enums\ReportStatus;
use App\Models\Booking;
use App\Models\Report;
use App\Models\User;
use App\Notifications\Booking\NonCompletionNotification;
use Illuminate\Validation\ValidationException;

class ResolveNonCompletionDisputeAction
{
    public function __construct(protected LogActivityAction $activityLogger)
    {
    }

    /** @param 'upheld'|'overturned'|'inconclusive' $decision */
    public function execute(Booking $booking, User $admin, string $decision, string $reason): Booking
    {
        if ($booking->non_completion_review_status !== 'pending_admin') {
            throw ValidationException::withMessages(['status' => ['This booking has no no-show report awaiting review.']]);
        }

        // The reported party gets the full dispute window before the admin decides.
        if (! $booking->canDecideNonCompletion()) {
            $until = $booking->non_completion_dispute_deadline_at?->format('M j, Y g:i A');

            throw ValidationException::withMessages([
                'status' => ["The reported party can still respond until {$until}. You can decide after they respond or when that time passes."],
            ]);
        }

        // Nothing is cleared: the statement, evidence, dispute and decision all stay on the booking.
        $booking->non_completion_review_status = $decision;
        $booking->non_completion_admin_notes = $reason;
        $booking->non_completion_resolved_at = now();
        $booking->non_completion_decided_by = $admin->id;

        // Upheld: a confirmed no-show ends the booking as Not Completed (the client may review it).
        // Overturned or inconclusive: no finding is made against anyone and the booking carries on.
        $booking->status = $decision === 'upheld' ? BookingStatus::NoShow : BookingStatus::Confirmed;
        $booking->save();

        Report::where('target_type', 'booking')
            ->where('reference_id', (string) $booking->id)
            ->where('reason', 'No-show dispute')
            ->whereIn('status', [ReportStatus::Submitted->value, ReportStatus::UnderReview->value])
            ->update([
                'status' => match ($decision) {
                    'upheld' => ReportStatus::Upheld->value,
                    'overturned' => ReportStatus::Dismissed->value,
                    default => ReportStatus::Closed->value,
                },
                'resolved_at' => now(),
            ]);

        $fresh = $booking->fresh();
        foreach ([$fresh->client, $fresh->photographer] as $party) {
            $party?->notify(new NonCompletionNotification($fresh, $decision));
        }

        $this->activityLogger->execute(
            causer: $admin,
            subject: $fresh,
            action: 'booking.non_completion_'.$decision,
            description: "Admin marked the no-show report on booking #{$fresh->id} as ".($decision === 'overturned' ? 'dismissed' : $decision),
            metadata: ['reason' => $reason],
        );

        return $fresh;
    }
}