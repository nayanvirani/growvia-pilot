<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channel_accounts', fn (Blueprint $t) => $t->json('advice')->nullable());
    }

    public function down(): void
    {
        Schema::table('channel_accounts', fn (Blueprint $t) => $t->dropColumn('advice'));
    }
};
