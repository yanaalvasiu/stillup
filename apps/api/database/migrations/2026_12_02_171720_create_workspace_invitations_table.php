<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_invitations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('invited_by')->constrained('users')->cascadeOnDelete();
            $table->string('email');
            $table->string('role', 16);
            $table->char('token_hash', 64)->unique(); // sha256 of the emailed token; the token itself is never stored
            $table->dateTime('expires_at', 6);
            $table->dateTime('accepted_at', 6)->nullable();
            $table->timestamps(6);
        });

        DB::statement("alter table workspace_invitations add constraint workspace_invitations_role_check check (role in ('owner','admin','editor','viewer'))");
        // At most one pending invitation per workspace and email (re-inviting replaces it).
        DB::statement('alter table workspace_invitations add column pending_email varchar(255) generated always as (if(accepted_at is null, lower(email), null)) stored, add unique index workspace_invitations_pending_unique (workspace_id, pending_email)');
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_invitations');
    }
};
