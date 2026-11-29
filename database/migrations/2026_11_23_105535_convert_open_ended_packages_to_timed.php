<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('packages')->where('schedule_mode', 'open')->update([
            'schedule_mode' => 'timed',
            'duration_minutes' => DB::raw('COALESCE(duration_minutes, 480)'),
        ]);
    }

    public function down(): void
    {
        // Nothing to restore: open-ended packages no longer exist.
    }
};