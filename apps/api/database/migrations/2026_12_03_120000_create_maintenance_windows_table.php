<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_windows', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('monitor_id')->constrained()->cascadeOnDelete();
            $t->dateTime('starts_at', 6);
            $t->dateTime('ends_at', 6);
            $t->string('note', 255)->nullable(); // private, never on the public status page
            $t->timestamps(6);
            $t->index(['monitor_id', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maintenance_windows');
    }
};
