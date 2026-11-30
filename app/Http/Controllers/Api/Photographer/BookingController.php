<?php

namespace App\Http\Controllers\Api\Photographer;

use App\Actions\Booking\AcceptBookingAction;
use App\Actions\Booking\DecideBookingCancellationAction;
use App\Actions\Booking\DecideBookingExtensionAction;
use App\Actions\Booking\DecideBookingRescheduleAction;
use App\Actions\Booking\RejectBookingAction;
use App\Enums\BookingExtensionStatus;
use App\Enums\CancellationDecision;
use App\Http\Controllers\Controller;
use App\Http\Requests\DeclineBookingExtensionRequest;
use App\Http\Requests\RejectBookingRequest;
use App\Http\Resources\BookingResource;
use App\Models\Booking;
use App\Models\BookingExtension;
use App\Traits\ApiResponses;
use Illuminate\Http\Request;

class BookingController extends Controller
{
    use ApiResponses;

    public function index(Request $request)
    {
        app(\App\Actions\Booking\ExpireStaleBookingHoldsAction::class)->executeThrottled();

        return $this->success(
            BookingResource::collection($request->user()->bookingsAsPhotographer()->latest()->get())
        );
    }

    /** Records a booking the photographer took outside the platform, for one of their walk-in clients. */
    public function storeManual(\App\Http\Requests\CreateManualBookingRequest $request, \App\Actions\Booking\CreateManualBookingAction $action)
    {
        $booking = $action->execute($request->user(), $request->validated());

        return $this->success(new BookingResource($booking), 'Manual booking recorded.', 201);
    }

    /**
     * GET /photographer/availability/slots?date=YYYY-MM-DD[&start_time=HH:mm]
     *
     * What the manual-booking dialog may offer: the SAME rules as the public booking calendar
     * (usual hours, one-off windows, blocks, existing bookings, slot interval), except the
     * client "minimum notice" rule, because a walk-in can be booked for later today.
     * With start_time, also returns the end times that fit after that start.
     */
    public function manualSlots(Request $request, \App\Services\Photographer\AvailabilityService $availability)
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'start_time' => ['nullable', 'date_format:H:i'],
        ]);

        $photographer = $request->user();
        $step = (int) ($photographer->slot_interval_minutes ?: 60);

        // A start time is offered when the photographer is free at that moment (one step long).
        $startTimes = $availability->getAvailableStartTimes($photographer, $data['date'], $step, null, 0);

        $endTimes = [];
        if (! empty($data['start_time'])) {
            $start = \Carbon\Carbon::parse("{$data['date']} {$data['start_time']}");

            // Grow the duration one step at a time while the chosen start still fits. Once a
            // longer duration hits a block, a booking or the end of the hours, longer ones will too.
            for ($minutes = $step; $minutes <= 12 * 60; $minutes += $step) {
                $end = $start->copy()->addMinutes($minutes);

                if (! $end->isSameDay($start)) {
                    break;
                }

                $fits = in_array(
                    $data['start_time'],
                    $availability->getAvailableStartTimes($photographer, $data['date'], $minutes, null, 0),
                    true
                );

                if (! $fits) {
                    break;
                }

                $endTimes[] = $end->format('H:i');
            }
        }

        return $this->success([
            'date' => $data['date'],
            'start_times' => $startTimes,
            'end_times' => $endTimes,
        ]);
    }

    public function show(Booking $booking)
    {
        $this->authorize('view', $booking);

        app(\App\Actions\Booking\ExpireStaleBookingHoldsAction::class)->executeThrottled();

        return $this->success(new BookingResource($booking->refresh()));
    }

    public function accept(Booking $booking, AcceptBookingAction $action)
    {
        $this->authorize('respond', $booking);

        $booking = $action->execute($booking);

        return $this->success(
            new BookingResource($booking),
            $booking->status === \App\Enums\BookingStatus::Waitlisted
                ? 'Another paid booking already holds this schedule, so this request was added to the waitlist instead of being confirmed.'
                : 'Booking accepted.'
        );
    }

    public function reject(RejectBookingRequest $request, Booking $booking, RejectBookingAction $action)
    {
        $this->authorize('respond', $booking);

        $booking = $action->execute($booking, $request->validated('reason'));

        // The oldest waiting request for this time moves up to Pending.
        app(\App\Actions\Booking\PromoteNextWaitlistedAction::class)->execute($booking);

        return $this->success(new BookingResource($booking), 'Booking request declined.');
    }

        public function disputeNonCompletion(\App\Http\Requests\DisputeBookingNonCompletionRequest $request, Booking $booking, \App\Actions\Booking\DisputeBookingNonCompletionAction $action)
    {
        $this->authorize('view', $booking);

        $booking = $action->execute($booking, $request->user(), $request->validated('reason'), $request->file('evidence', []));

        return $this->success(new BookingResource($booking), 'Dispute submitted.');
    }

    public function approveCancellation(Booking $booking, DecideBookingCancellationAction $action)
    {
        $this->authorize('decideCancellation', $booking);

        $booking = $action->execute($booking, CancellationDecision::Approved);

        // The oldest waiting request for this time moves up to Pending.
        app(\App\Actions\Booking\PromoteNextWaitlistedAction::class)->execute($booking);

        return $this->success(new BookingResource($booking), 'Cancellation approved.');
    }

        public function rejectCancellation(Request $request, Booking $booking, DecideBookingCancellationAction $action)
    {
        $this->authorize('decideCancellation', $booking);

        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        $booking = $action->execute($booking, CancellationDecision::Rejected, $data['reason']);

        return $this->success(new BookingResource($booking), 'Cancellation request declined.');
    }

    public function approveReschedule(Booking $booking, DecideBookingRescheduleAction $action)
    {
        $this->authorize('decideReschedule', $booking);

        return $this->success(new BookingResource($action->execute($booking, CancellationDecision::Approved)), 'Reschedule approved.');
    }

    public function rejectReschedule(Booking $booking, DecideBookingRescheduleAction $action)
    {
        $this->authorize('decideReschedule', $booking);

        return $this->success(new BookingResource($action->execute($booking, CancellationDecision::Rejected)), 'Reschedule request declined.');
    }

    public function approveModification(Booking $booking, \App\Actions\Booking\DecideBookingModificationAction $action)
    {
        $this->authorize('decideReschedule', $booking);

        return $this->success(new BookingResource($action->execute($booking, CancellationDecision::Approved)), 'Modification approved.');
    }

    public function rejectModification(Booking $booking, \App\Actions\Booking\DecideBookingModificationAction $action)
    {
        $this->authorize('decideReschedule', $booking);

        return $this->success(new BookingResource($action->execute($booking, CancellationDecision::Rejected)), 'Modification request declined.');
    }

    /** The photographer cancels a CONFIRMED booking (to turn down a new request they use "decline"). */
        public function cancel(RejectBookingRequest $request, Booking $booking, \App\Actions\Booking\CancelBookingByPhotographerAction $action)
    {
        $this->authorize('respond', $booking);

        // Read BEFORE cancelling: a booking with a payment frees its time through the slot offer instead.
        $hadPayment = in_array($booking->payment_status, [
            \App\Enums\BookingPaymentStatus::PendingVerification,
            \App\Enums\BookingPaymentStatus::PartiallyPaid,
            \App\Enums\BookingPaymentStatus::FullyPaid,
        ], true);

        $booking = $action->execute($booking, $request->validated('reason'));

        app(\App\Actions\Booking\PromoteNextWaitlistedAction::class)->execute($booking);

        return $this->success(new BookingResource($booking), 'Booking cancelled.');
    }

    public function approveExtension(Booking $booking, BookingExtension $extension, DecideBookingExtensionAction $action)
    {
        $this->authorize('decideExtension', $booking);
        abort_unless($extension->booking_id === $booking->id, 404);

        $action->execute($extension, BookingExtensionStatus::Approved);

        return $this->success(new BookingResource($booking->fresh()), 'Extension approved. The client has been notified of the additional charge.');
    }

    public function declineExtension(DeclineBookingExtensionRequest $request, Booking $booking, BookingExtension $extension, DecideBookingExtensionAction $action)
    {
        $this->authorize('decideExtension', $booking);
        abort_unless($extension->booking_id === $booking->id, 404);

        $action->execute($extension, BookingExtensionStatus::Declined, $request->validated('reason'));

        return $this->success(new BookingResource($booking->fresh()), 'Extension declined.');
    }
}