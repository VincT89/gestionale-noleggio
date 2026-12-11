<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('public_bookings', function (Blueprint $table) {
            $table->timestamp('cancellation_requested_at')->nullable()->index();
            $table->string('cancellation_request_reason', 16)->nullable();
            $table->text('cancellation_request_note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('public_bookings', function (Blueprint $table) {
            $table->dropIndex(['cancellation_requested_at']);
            $table->dropColumn(['cancellation_requested_at', 'cancellation_request_reason', 'cancellation_request_note']);
        });
    }
};
