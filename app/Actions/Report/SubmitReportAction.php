<?php

namespace App\Actions\Report;

use App\Actions\ActivityLog\LogActivityAction;
use App\Enums\ReportStatus;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Report;
use App\Models\User;
use App\Notifications\ReportActivityNotification;
use App\Notifications\ReportSubmittedNotification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class SubmitReportAction
{
    public function __construct(protected LogActivityAction $activityLogger)
    {
    }

    /**
     * @param  array{target_type: string, reference_id?: ?string, reason: string, details: string, requested_action: string}  $data
     * @param  UploadedFile[]  $evidence
     */
    public function execute(User $reporter, array $data, array $evidence = []): Report
    {
        $attachments = array_map(function (UploadedFile $file) {
            $path = $file->store('reports', 'public');

            return [
                'path' => $path,
                'url' => Storage::disk('public')->url($path),
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getClientMimeType(),
            ];
        }, $evidence);

        $report = Report::create([
            'reporter_id' => $reporter->id,
            'reported_user_id' => $this->reportedUserId($reporter, $data),
            'target_type' => $data['target_type'],
            'reference_id' => $data['reference_id'] ?? null,
            'reason' => $data['reason'],

            'details' => $data['details'],
            'requested_action' => $data['requested_action'],
            'status' => ReportStatus::Submitted,
            'attachments' => $attachments,
        ]);

        $this->activityLogger->execute(
            causer: $reporter,
            subject: $report,
            action: 'report.submitted',
            description: "Filed a report ({$data['target_type']} / {$data['reason']})",
            metadata: [],
        );

        $fresh = $report->fresh();

        // A failed notification must never block the report from being filed.
        try {
            User::query()
                ->where('account_type', 'administrator')
                ->get()
                ->each(fn (User $admin) => $admin->notify(new ReportSubmittedNotification($fresh)));

            if ($fresh->reportedUser) {
                $fresh->reportedUser->notify(new ReportActivityNotification(
                    $fresh,
                    'A report was filed about you',
                    "Report {$fresh->referenceCode()} was filed about you. Open My Reports to read it and send your side.",
                ));
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return $fresh;
    }
        /** Who the report is about. Platform Bug and Other reports have no reported party. */
    private function reportedUserId(User $reporter, array $data): ?int
    {
        $reference = $data['reference_id'] ?? null;

        return match ($data['target_type']) {
            'client', 'studio' => $reference ? (int) $reference : null,
            'booking' => ($booking = Booking::find($reference)) ? $this->otherParty($booking, $reporter) : null,
            'payment' => ($payment = Payment::with('booking')->find($reference)) && $payment->booking
                ? $this->otherParty($payment->booking, $reporter)
                : null,
            default => null,
        };
    }

    private function otherParty(Booking $booking, User $reporter): ?int
    {
        return $reporter->id === $booking->client_id ? $booking->photographer_id : $booking->client_id;
    }
}