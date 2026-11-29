<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The original constraint only allowed pending/accepted/confirmed/rejected/cancelled/completed,
// so MySQL would refuse 'waitlisted', 'expired' and 'no_show'. Safe to run if it was already fixed.
return new class extends Migration
{
    private const ALLOWED = "'pending','accepted','confirmed','rejected','cancelled','completed','expired','no_show','waitlisted'";

    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'mysql') {
            return;
        }

        foreach (['DROP CHECK', 'DROP CONSTRAINT'] as $drop) {
            try {
                DB::statement("ALTER TABLE bookings {$drop} chk_booking_status");
                break;
            } catch (\Throwable $e) {
                // not present, or the other server flavour: try the next form
            }
        }

        DB::statement('ALTER TABLE bookings ADD CONSTRAINT chk_booking_status CHECK (status IN ('.self::ALLOWED.'))');
    }

    public function down(): void
    {
        // Intentionally empty: narrowing the list again would break existing waitlisted/expired rows.
    }
};