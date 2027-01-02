<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->decimal('discount', 14, 2)->nullable()); // Null: the shop does not tell.
        Schema::table('leads', fn (Blueprint $t) => $t->json('tags')->nullable());
        Schema::table('products', fn (Blueprint $t) => $t->json('tags')->nullable());
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('discount'));
        Schema::table('leads', fn (Blueprint $t) => $t->dropColumn('tags'));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('tags'));
    }
};
