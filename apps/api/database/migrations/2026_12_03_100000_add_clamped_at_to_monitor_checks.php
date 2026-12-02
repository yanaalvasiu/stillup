<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('monitor_checks', fn (Blueprint $t) => $t->timestampTz('clamped_at')->nullable());
        // Same clamp as ingest: the probe's clock bounded by the run's slot and the time we stored it.
        DB::statement('update monitor_checks c set clamped_at = least(greatest(c.observed_at, r.scheduled_at), c.created_at) from check_runs r where r.id = c.check_run_id');
        DB::statement('alter table monitor_checks alter column clamped_at set not null');
        Schema::table('monitor_checks', fn (Blueprint $t) => $t->index(['monitor_id', 'clamped_at']));
    }

    public function down(): void
    {
        Schema::table('monitor_checks', function (Blueprint $t) {
            $t->dropIndex(['monitor_id', 'clamped_at']);
            $t->dropColumn('clamped_at');
        });
    }
};
