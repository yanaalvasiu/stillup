<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Transactional outbox: one row per incident event per channel. The unique key is what stops duplicate sends. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alert_deliveries', function (Blueprint $table) {
            $table->id();
            $table->string('dedupe_key', 120)->unique();   // incident:event:channel
            $table->foreignUlid('channel_id')->constrained('alert_channels')->cascadeOnDelete();
            $table->foreignUlid('incident_id')->constrained()->cascadeOnDelete();
            $table->string('event', 16);
            $table->json('payload');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('next_attempt_at');
            $table->timestampTz('locked_until')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('failed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestampsTz();
            $table->index(['sent_at', 'failed_at', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_deliveries');
    }
};
