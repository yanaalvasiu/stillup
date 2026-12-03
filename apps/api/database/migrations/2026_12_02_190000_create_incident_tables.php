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
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->unsignedInteger('consecutive_successes')->default(0);
            $table->dateTime('first_failure_at', 6)->nullable();
            $table->dateTime('first_success_at', 6)->nullable();
            $table->dateTime('last_scheduled_at', 6)->nullable(); // server-owned ordering key; late results are ignored
            $table->dateTime('last_observed_at', 6)->nullable();   // last up/down observation, drives derived unknown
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
            $table->dateTime('effective_at', 6);
            $table->string('reason', 64);
            $table->foreignUlid('check_run_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps(6);
            $table->index(['monitor_id', 'effective_at']);
        });

        Schema::create('incidents', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('monitor_id')->constrained()->cascadeOnDelete();
            $table->string('condition', 16)->default('down');
            $table->string('status', 16)->default('open');
            $table->string('severity', 16)->default('major');
            $table->dateTime('started_at', 6);
            $table->dateTime('acknowledged_at', 6)->nullable();
            $table->foreignUlid('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('resolved_at', 6)->nullable();
            $table->timestamps(6);
            $table->index(['workspace_id', 'started_at']);
            $table->index(['monitor_id', 'started_at']);
        });

        Schema::create('incident_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('incident_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('transition', 16);
            $table->text('comment')->nullable();
            $table->dateTime('occurred_at', 6);
            $table->timestamps(6);
            $table->index(['incident_id', 'occurred_at']);
        });

        DB::statement("alter table monitors add constraint monitors_state_check check (current_state in ('pending','up','suspect','degraded','down','recovering','paused'))");
        DB::statement('alter table monitors add constraint monitors_threshold_check check (failure_threshold > 0 and recovery_threshold > 0)');
        DB::statement("alter table check_runs add constraint check_runs_purpose_check check (purpose in ('scheduled','retry'))");
        DB::statement("alter table incidents add constraint incidents_status_check check (status in ('open','acknowledged','resolved'))");
        // One unresolved (open or acknowledged) incident per monitor and condition.
        // MySQL has no partial indexes: a generated flag (1 while unresolved, NULL after) makes the unique key partial.
        DB::statement("alter table incidents add column unresolved tinyint generated always as (if(status <> 'resolved', 1, null)) stored, add unique index incidents_one_unresolved (monitor_id, `condition`, unresolved)");
    }

    public function down(): void
    {
        Schema::dropIfExists('incident_events');
        Schema::dropIfExists('incidents');
        Schema::dropIfExists('monitor_state_events');
        // MySQL refuses to drop a column a CHECK constraint uses, so the constraints go first.
        DB::statement('alter table monitors drop check monitors_state_check, drop check monitors_threshold_check');
        DB::statement('alter table check_runs drop check check_runs_purpose_check');
        Schema::table('check_runs', fn (Blueprint $t) => $t->dropColumn('purpose'));
        Schema::table('monitors', fn (Blueprint $t) => $t->dropColumn([
            'current_state', 'consecutive_failures', 'consecutive_successes', 'first_failure_at', 'first_success_at',
            'last_scheduled_at', 'last_observed_at', 'failure_threshold', 'recovery_threshold',
        ]));
    }
};
