<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('monitors', function (Blueprint $table) {
            $table->unsignedInteger('latency_threshold_ms')->nullable(); // null turns degraded off
            $table->unsignedSmallInteger('degraded_threshold')->default(3); // consecutive slow checks
            $table->unsignedInteger('consecutive_slow')->default(0);
            $table->unsignedInteger('consecutive_fast')->default(0);
        });
        DB::statement('alter table monitors add constraint monitors_degraded_check check (degraded_threshold > 0)');
    }

    public function down(): void
    {
        DB::statement('alter table monitors drop check monitors_degraded_check');
        Schema::table('monitors', fn (Blueprint $t) => $t->dropColumn(['latency_threshold_ms', 'degraded_threshold', 'consecutive_slow', 'consecutive_fast']));
    }
};
