<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('amd_rent_mail_outbox', function (Blueprint $table) {
            $table->id();
            $table->string('dedup_key', 64)->unique();
            $table->string('event', 48);
            $table->string('audience', 16);
            $table->string('recipient', 254);
            $table->json('payload');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('available_at');
            $table->timestamp('claimed_until')->nullable();
            $table->uuid('claim_token')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('last_error')->nullable();
            $table->timestamps();
            $table->index(['sent_at', 'failed_at', 'available_at'], 'amd_rent_mail_pending');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('amd_rent_mail_outbox');
    }
};
