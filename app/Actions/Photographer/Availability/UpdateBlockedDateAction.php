<?php

namespace App\Actions\Photographer\Availability;

use App\Models\BlockedDate;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class UpdateBlockedDateAction
{
    public function __construct(protected CreateBlockedDateAction $checker)
    {
    }

    public function execute(BlockedDate $block, array $data): BlockedDate
    {
        $date = $data['date'] ?? $block->date->format('Y-m-d');
        $start = $this->checker->clock(array_key_exists('start_time', $data) ? $data['start_time'] : $block->start_time);
        $end = $this->checker->clock(array_key_exists('end_time', $data) ? $data['end_time'] : $block->end_time);

        return DB::transaction(function () use ($block, $data, $date, $start, $end) {
            User::where('id', $block->user_id)->lockForUpdate()->firstOrFail();

            $this->checker->assertNoOverlap($block->user, $date, $start, $end, $block->id);
            $this->checker->assertNoConfirmedBooking($block->user, $date, $start, $end);

            $block->fill([
                'date' => $date,
                'start_time' => $start,
                'end_time' => $end,
                'reason' => $data['reason'] ?? $block->reason,
            ])->save();

            return $block->fresh();
        });
    }
}