<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference_code' => $this->referenceCode(),
            'target_type' => $this->target_type,
            'reference_id' => $this->reference_id,
            'reference_label' => $this->referenceLabel(),
            'reason' => $this->reason,

            'details' => $this->details,
            'has_response' => $this->response !== null,
            'response' => $request->user()?->id === $this->reported_user_id ? $this->response : null,
            'response_attachments' => $request->user()?->id === $this->reported_user_id ? ($this->response_attachments ?? []) : [],
            'responded_at' => $this->responded_at,
            'response_deadline' => $this->reported_user_id ? $this->responseDeadline() : null,
            'can_respond' => $request->user()?->id === $this->reported_user_id
                && $this->isOpen()
                && $this->response === null
                && now()->lte($this->responseDeadline()),
            'is_reporter' => $this->reporter_id === $request->user()?->id,
            'requested_action' => $this->requested_action,
            'status' => $this->status,
            'attachments' => $this->attachments,
            'notes' => ReportNoteResource::collection($this->whenLoaded('notes')),
            'created_at' => $this->created_at,
            'resolved_at' => $this->resolved_at,
        ];
    }
}