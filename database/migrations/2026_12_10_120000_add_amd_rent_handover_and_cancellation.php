<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('rental_checklists', 'driver_verification')) {
            Schema::table('rental_checklists', fn (Blueprint $table) => $table->json('driver_verification')->nullable());
        }
        if (!Schema::hasColumn('public_bookings', 'cancellation_details')) {
            Schema::table('public_bookings', fn (Blueprint $table) => $table->json('cancellation_details')->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('public_bookings', fn (Blueprint $table) => $table->dropColumn('cancellation_details'));
        Schema::table('rental_checklists', fn (Blueprint $table) => $table->dropColumn('driver_verification'));
    }
};
