<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Only the country of the delivery address, to count orders per country. Names and addresses stay in the shop.
        Schema::table('orders', fn (Blueprint $t) => $t->string('country', 2)->nullable());
        Schema::table('channel_accounts', fn (Blueprint $t) => $t->json('scopes')->nullable());
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('country'));
        Schema::table('channel_accounts', fn (Blueprint $t) => $t->dropColumn('scopes'));
    }
};
