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
            $table->dateTime('next_attempt_at', 6);
            $table->dateTime('locked_until', 6)->nullable();
            $table->dateTime('sent_at', 6)->nullable();
            $table->dateTime('failed_at', 6)->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps(6);
            $table->index(['sent_at', 'failed_at', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_deliveries');
    }
};
