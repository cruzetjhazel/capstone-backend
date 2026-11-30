<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('reports')->where('status', 'resolved')->update(['status' => 'closed']);
        DB::table('reports')->where('status', 'pending')->update(['status' => 'submitted']);
    }

    public function down(): void
    {
        // Legacy values are not restored.
    }
};