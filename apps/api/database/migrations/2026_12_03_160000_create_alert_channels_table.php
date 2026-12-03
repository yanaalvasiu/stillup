<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alert_channels', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('type', 16);
            $table->string('name', 80);
            $table->text('config');           // encrypted JSON: webhook url and signing secret
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE alert_channels ADD CONSTRAINT alert_channels_type_check CHECK (type IN ('email', 'webhook'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_channels');
    }
};
