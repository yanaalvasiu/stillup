<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('monitors', fn (Blueprint $t) => $t->boolean('published')->default(false)); // shown on the public status page
    }

    public function down(): void
    {
        Schema::table('monitors', fn (Blueprint $t) => $t->dropColumn('published'));
    }
};
