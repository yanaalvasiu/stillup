<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Minimal columns the scheduler and probe contract need; monitor CRUD (#23) adds the rest.
        Schema::create('monitors', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('url');
            $table->string('method', 8)->default('GET');
            $table->unsignedInteger('interval_seconds')->default(60);
            $table->unsignedInteger('timeout_ms')->default(10000);
            $table->unsignedSmallInteger('status_min')->default(200);
            $table->unsignedSmallInteger('status_max')->default(299);
            $table->boolean('enabled')->default(true);
            $table->dateTime('next_check_at', 6)->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps(6);
            $table->index(['enabled', 'next_check_at']);
        });

        Schema::create('probes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name');
            $table->string('region', 32)->default('local');
            $table->char('token_hash', 64)->unique(); // sha256 of the token; the token itself is never stored
            $table->dateTime('last_seen_at', 6)->nullable();
            $table->timestamps(6);
        });

        Schema::create('check_runs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('monitor_id')->constrained()->cascadeOnDelete();
            $table->dateTime('scheduled_at', 6);
            $table->unsignedInteger('revision');
            $table->dateTime('deadline_at', 6);
            $table->string('status', 16)->default('queued');
            $table->foreignUlid('probe_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('attempt')->default(0);
            $table->dateTime('lease_expires_at', 6)->nullable();
            $table->timestamps(6);
            $table->unique(['monitor_id', 'scheduled_at']);
            $table->index(['status', 'scheduled_at']);
        });

        Schema::create('monitor_checks', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('check_run_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('monitor_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('probe_id')->nullable()->constrained()->nullOnDelete(); // keep history if a probe is removed
            $table->unsignedSmallInteger('attempt');
            $table->string('outcome', 8);
            $table->string('error_class', 16)->nullable();
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->dateTime('observed_at', 6);
            foreach (['dns_ms', 'connect_ms', 'tls_ms', 'ttfb_ms', 'total_ms'] as $col) {
                $table->unsignedInteger($col);
            }
            $table->timestamps(6);
            // Single local probe for now; multi-probe v2 widens this to include probe_id.
            $table->unique(['check_run_id', 'attempt']);
            $table->index(['monitor_id', 'observed_at']);
        });

        DB::statement('alter table monitors add constraint monitors_interval_check check (interval_seconds > 0 and timeout_ms > 0)');
        DB::statement("alter table monitors add constraint monitors_method_check check (method in ('GET','HEAD'))");
        DB::statement("alter table check_runs add constraint check_runs_status_check check (status in ('queued','leased','completed','expired'))");
        DB::statement("alter table monitor_checks add constraint monitor_checks_outcome_check check (outcome in ('up','down','unknown'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('monitor_checks');
        Schema::dropIfExists('check_runs');
        Schema::dropIfExists('probes');
        Schema::dropIfExists('monitors');
    }
};
