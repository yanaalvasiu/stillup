<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Seconds, not percentages: they add up across buckets. Buckets are UTC.
        Schema::create('monitor_rollups', function (Blueprint $table) {
            $table->foreignUlid('monitor_id')->constrained()->cascadeOnDelete();
            $table->string('period', 4);
            $table->dateTime('bucket_start', 6);
            $table->unsignedInteger('window_seconds');   // bucket length minus paused time
            $table->unsignedInteger('known_seconds');
            $table->unsignedInteger('downtime_seconds');
            $table->unsignedInteger('checks_up')->default(0);
            $table->unsignedInteger('checks_down')->default(0);
            $table->unsignedInteger('checks_unknown')->default(0);
            $table->unsignedBigInteger('latency_sum_ms')->default(0); // over up checks
            $table->unsignedInteger('latency_max_ms')->nullable();
            $table->dateTime('computed_at', 6);
            $table->primary(['monitor_id', 'period', 'bucket_start']);
        });
        DB::statement("alter table monitor_rollups add constraint monitor_rollups_period_check check (period in ('hour','day'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('monitor_rollups');
    }
};
