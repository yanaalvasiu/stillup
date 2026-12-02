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
            $t->timestampTz('starts_at');
            $t->timestampTz('ends_at');
            $t->string('note', 255)->nullable(); // private, never on the public status page
            $t->timestampsTz();
            $t->index(['monitor_id', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maintenance_windows');
    }
};
