<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('monitors', fn (Blueprint $t) => $t->boolean('show_latency')->default(false)); // average response time on the public page
    }

    public function down(): void
    {
        Schema::table('monitors', fn (Blueprint $t) => $t->dropColumn('show_latency'));
    }
};
