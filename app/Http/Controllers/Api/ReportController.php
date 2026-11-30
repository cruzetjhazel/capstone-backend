<?php

namespace App\Http\Controllers\Api;

use App\Actions\Report\SubmitReportAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\SubmitReportRequest;
use App\Http\Resources\ReportResource;
use App\Models\Report;
use App\Notifications\ReportActivityNotification;
use Illuminate\Validation\ValidationException;
use App\Traits\ApiResponses;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    use ApiResponses;

    public function index(Request $request)
    {
        $this->authorize('viewAny', Report::class);

        $reports = Report::with('notes')
            ->where(fn ($q) => $q
                ->where('reporter_id', $request->user()->id)
                ->orWhere('reported_user_id', $request->user()->id))
            ->latest()
            ->get();

        return $this->success(ReportResource::collection($reports));
    }

    public function store(SubmitReportRequest $request, SubmitReportAction $action)
    {
        $report = $action->execute(
            $request->user(),
            $request->validated(),
            $request->file('evidence', [])
        );

        return $this->success(new ReportResource($report->load('notes')), 'Report submitted.', 201);
    }

    /** GET /client/reports/photographers?search= — small list for the Report a Problem picker. */
    public function photographers(Request $request)
    {
        $request->validate(['search' => ['nullable', 'string', 'max:100']]);

        $photographers = \App\Models\User::query()
            ->where('account_type', \App\Enums\AccountType::Photographer)
            ->where('id', '!=', $request->user()->id)
            ->whereHas('photographerApplication', fn ($q) =>
                $q->where('status', \App\Enums\PhotographerApplicationStatus::Approved)
            )
            ->when($request->filled('search'), fn ($q) =>
                $q->where('name', 'like', '%'.$request->string('search')->toString().'%')
            )
            ->with(['photographerApplication:id,user_id,photographer_type', 'photographerProfile'])
            ->orderBy('name')
            ->limit(20)
            ->get()
            ->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'avatar' => $u->photographerProfile?->profile_photo_path
                    ? \Illuminate\Support\Facades\Storage::disk('public')->url($u->photographerProfile->profile_photo_path)
                    : null,
                'type' => $u->photographerApplication?->photographer_type?->value === 'studio' ? 'Studio' : 'Freelancer',
            ])
            ->values();

        return $this->success($photographers);
    }

        /** GET /photographer/reports/clients?search= — clients who have booked this photographer. */
    public function clients(Request $request)
    {
        abort_unless($request->user()->account_type === \App\Enums\AccountType::Photographer, 403);

        $request->validate(['search' => ['nullable', 'string', 'max:100']]);

        $clientIds = \App\Models\Booking::where('photographer_id', $request->user()->id)
            ->whereNotNull('client_id')
            ->pluck('client_id')
            ->unique();

        $clients = \App\Models\User::query()
            ->whereIn('id', $clientIds)
            ->when($request->filled('search'), fn ($q) =>
                $q->where('name', 'like', '%'.$request->string('search')->toString().'%')
            )
            ->orderBy('name')
            ->limit(20)
            ->get()
            ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'avatar' => null])
            ->values();

        return $this->success($clients);
    }

    /** GET /photographer/reports/bookings — this photographer's bookings that can still be reported. */
    public function bookings(Request $request)
    {
        abort_unless($request->user()->account_type === \App\Enums\AccountType::Photographer, 403);

        $bookings = \App\Models\Booking::query()
            ->where('photographer_id', $request->user()->id)
            ->where('is_manual', false)
            ->where('status', '!=', \App\Enums\BookingStatus::Completed->value)
            ->with('client:id,name')
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn ($b) => [
                'id' => $b->id,
                'client_name' => $b->client?->name ?? 'Client',
                'event_type' => $b->event_type,
                'event_date' => $b->event_date?->format('Y-m-d'),
                'status' => $b->status->value,
            ])
            ->values();

        return $this->success($bookings);
    }

    /** GET /photographer/reports/payments — payments on this photographer's bookings. */
    public function payments(Request $request)
    {
        abort_unless($request->user()->account_type === \App\Enums\AccountType::Photographer, 403);

        $payments = \App\Models\Payment::query()
            ->whereHas('booking', fn ($q) => $q->where('photographer_id', $request->user()->id))
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'booking_id' => $p->booking_id,
                'reference_number' => $p->reference_number,
                'amount' => $p->amount,
                'payment_date' => $p->payment_date,
                'matching_status' => $p->matching_status,
            ])
            ->values();

        return $this->success($payments);
    }

    /** POST /{client|photographer}/reports/{report}/response — the reported party's optional response. */
    public function respond(Request $request, Report $report)
    {
        $this->authorize('respond', $report);

        if (! $report->isOpen()) {
            throw ValidationException::withMessages([
                'response' => ['This report is already Resolved or Closed, so a response can no longer be added.'],
            ]);
        }

        if (now()->gt($report->responseDeadline())) {
            throw ValidationException::withMessages([
                'response' => ['The 48-hour window to respond has ended.'],
            ]);
        }

        if ($report->response !== null) {
            throw ValidationException::withMessages(['response' => ['You have already sent your response.']]);
        }

        $data = $request->validate([
            'response' => ['required', 'string', 'min:10', 'max:2000'],
            'evidence' => ['nullable', 'array', 'max:3'],
            'evidence.*' => ['file', 'mimes:jpg,jpeg,png,pdf', 'max:2048'],
        ], [
            'evidence.max' => 'You can attach up to 3 files.',
            'evidence.*.mimes' => 'Attachments must be PNG, JPG, JPEG or PDF files.',
            'evidence.*.max' => 'Each attachment must be 2 MB or smaller.',
            'evidence.*.uploaded' => 'An attachment could not be uploaded. Make sure each file is 2 MB or smaller.',
        ]);

        $attachments = array_map(function (\Illuminate\Http\UploadedFile $file) {
            $path = $file->store('reports/responses', 'public');

            return [
                'path' => $path,
                'url' => \Illuminate\Support\Facades\Storage::disk('public')->url($path),
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getClientMimeType(),
            ];
        }, $request->file('evidence', []));

        $report->update([
            'response' => $data['response'],
            'response_attachments' => $attachments,
            'responded_at' => now(),
        ]);

        try {
            \App\Models\User::query()
                ->where('account_type', 'administrator')
                ->get()
                ->push($report->reporter)
                ->each(fn ($u) => $u->notify(new ReportActivityNotification(
                    $report,
                    'Response added to report '.$report->referenceCode(),
                    'The reported party sent their side of the report.',
                )));
        } catch (\Throwable $e) {
            report($e);
        }

        return $this->success(new ReportResource($report->fresh('notes')), 'Response sent.');
    }

    public function show(Request $request, Report $report)
    {
        $this->authorize('view', $report);

        return $this->success(new ReportResource($report->load('notes')));
    }
}