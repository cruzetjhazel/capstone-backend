<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('photographer_travel_fees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('zone', 30);
            $table->decimal('amount', 10, 2)->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'zone']);
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->string('travel_zone', 30)->nullable()->after('barangay_id');
            $table->decimal('travel_fee', 10, 2)->default(0)->after('travel_zone');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['travel_zone', 'travel_fee']);
        });
        Schema::dropIfExists('photographer_travel_fees');
    }
};