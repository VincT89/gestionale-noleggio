<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /** Null preserves the single mileage formula on existing price lists, including those with no daily limit. */
        Schema::table('vehicle_pricelists', fn (Blueprint $table) => $table->json('free_mileage_supplement')->nullable());
    }

    public function down(): void
    {
        Schema::table('vehicle_pricelists', fn (Blueprint $table) => $table->dropColumn('free_mileage_supplement'));
    }
};
