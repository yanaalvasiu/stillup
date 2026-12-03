<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE alert_channels DROP CONSTRAINT alert_channels_type_check');
        DB::statement("ALTER TABLE alert_channels ADD CONSTRAINT alert_channels_type_check CHECK (type IN ('email', 'webhook', 'discord', 'telegram'))");
    }

    public function down(): void
    {
        DB::statement("DELETE FROM alert_channels WHERE type IN ('discord', 'telegram')");
        DB::statement('ALTER TABLE alert_channels DROP CONSTRAINT alert_channels_type_check');
        DB::statement("ALTER TABLE alert_channels ADD CONSTRAINT alert_channels_type_check CHECK (type IN ('email', 'webhook'))");
    }
};
