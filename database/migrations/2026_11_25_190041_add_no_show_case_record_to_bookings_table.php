<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->text('non_completion_statement')->nullable();
            $table->json('non_completion_evidence')->nullable();
            $table->json('non_completion_dispute_evidence')->nullable();
            $table->foreignId('non_completion_decided_by')->nullable()->constrained('users')->nullOnDelete();
        });

        // Keep the statements of reports filed before this change.
        DB::table('bookings')
            ->whereNotNull('non_completion_reason')
            ->whereNull('non_completion_statement')
            ->update(['non_completion_statement' => DB::raw('cancellation_reason')]);
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('non_completion_decided_by');
            $table->dropColumn(['non_completion_statement', 'non_completion_evidence', 'non_completion_dispute_evidence']);
        });
    }
};