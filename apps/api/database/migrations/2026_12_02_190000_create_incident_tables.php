<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // `unknown` is derived (Monitor::effectiveState), never stored.
        Schema::table('monitors', function (Blueprint $table) {
            $table->string('current_state', 16)->default('pending');
            $table->unsignedSmallInteger('consecutive_failures')->default(0);
            $table->unsignedSmallInteger('consecutive_successes')->default(0);
            $table->timestampTz('first_failure_at')->nullable();
            $table->timestampTz('first_success_at')->nullable();
            $table->timestampTz('last_scheduled_at')->nullable(); // server-owned ordering key; late results are ignored
            $table->timestampTz('last_observed_at')->nullable();   // last up/down observation, drives derived unknown
            $table->unsignedSmallInteger('failure_threshold')->default(3);
            $table->unsignedSmallInteger('recovery_threshold')->default(2);
        });
        Schema::table('check_runs', function (Blueprint $table) {
            $table->string('purpose', 16)->default('scheduled'); // retry runs are not availability samples
        });

        Schema::create('monitor_state_events', function (Blueprint $table) {
            $table->ulid('id')->primary(); // ulids sort in insert order, which breaks effective_at ties
            $table->foreignUlid('monitor_id')->constrained()->cascadeOnDelete();
            $table->string('old_state', 16);
            $table->string('new_state', 16);
            $table->timestampTz('effective_at');
            $table->string('reason', 64);
            $table->foreignUlid('check_run_id')->nullable()->constrained()->nullOnDelete();
            $table->timestampsTz();
            $table->index(['monitor_id', 'effective_at']);
        });

        Schema::create('incidents', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('monitor_id')->constrained()->cascadeOnDelete();
            $table->string('condition', 16)->default('down');
            $table->string('status', 16)->default('open');
            $table->string('severity', 16)->default('major');
            $table->timestampTz('started_at');
            $table->timestampTz('acknowledged_at')->nullable();
            $table->foreignUlid('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();
            $table->index(['workspace_id', 'started_at']);
            $table->index(['monitor_id', 'started_at']);
        });

        Schema::create('incident_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('incident_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('transition', 16);
            $table->text('comment')->nullable();
            $table->timestampTz('occurred_at');
            $table->timestampsTz();
            $table->index(['incident_id', 'occurred_at']);
        });

        DB::statement("alter table monitors add constraint monitors_state_check check (current_state in ('pending','up','suspect','degraded','down','recovering','paused'))");
        DB::statement('alter table monitors add constraint monitors_threshold_check check (failure_threshold > 0 and recovery_threshold > 0)');
        DB::statement("alter table check_runs add constraint check_runs_purpose_check check (purpose in ('scheduled','retry'))");
        DB::statement("alter table incidents add constraint incidents_status_check check (status in ('open','acknowledged','resolved'))");
        // One unresolved (open or acknowledged) incident per monitor and condition.
        DB::statement("create unique index incidents_one_unresolved on incidents (monitor_id, condition) where status <> 'resolved'");
    }

    public function down(): void
    {
        Schema::dropIfExists('incident_events');
        Schema::dropIfExists('incidents');
        Schema::dropIfExists('monitor_state_events');
        Schema::table('check_runs', fn (Blueprint $t) => $t->dropColumn('purpose'));
        Schema::table('monitors', fn (Blueprint $t) => $t->dropColumn([
            'current_state', 'consecutive_failures', 'consecutive_successes', 'first_failure_at', 'first_success_at',
            'last_scheduled_at', 'last_observed_at', 'failure_threshold', 'recovery_threshold',
        ]));
    }
};
