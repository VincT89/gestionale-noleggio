<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('public_delivery_locations', function (Blueprint $table) {
            /** Existing pickup and hotel services keep their availability until the renter saves their areas. */
            $table->boolean('fixed_pickup_enabled')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('public_delivery_locations', fn (Blueprint $table) => $table->dropColumn('fixed_pickup_enabled'));
    }
};
