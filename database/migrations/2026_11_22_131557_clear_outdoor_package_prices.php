<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('packages')->update(['outdoor_price' => null]);
    }

    public function down(): void
    {
        // Nothing to restore: the old outdoor prices are intentionally cleared.
    }
};