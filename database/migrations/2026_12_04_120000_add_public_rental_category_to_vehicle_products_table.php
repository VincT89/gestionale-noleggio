<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicle_products', function (Blueprint $table) {
            /** Existing segments need an explicit Admin choice; their names never determine an age requirement. */
            $table->string('public_rental_category', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vehicle_products', function (Blueprint $table) {
            $table->dropColumn('public_rental_category');
        });
    }
};
