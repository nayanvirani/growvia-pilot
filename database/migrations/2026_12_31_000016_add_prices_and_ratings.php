<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->decimal('unit_cost', 14, 2)->nullable()); // What one piece costs the shop. Never sent to an AI.
        Schema::table('tenants', fn (Blueprint $t) => $t->json('pricing')->nullable()); // Fees, shipping, tax and the share that should stay
        Schema::create('text_ratings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('content_item_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('type', 30);
            $t->boolean('good');
            $t->json('reasons')->nullable();
            $t->string('note', 1000)->nullable();
            $t->boolean('learn')->default(true); // The next texts take it into account.
            $t->timestamps();
            $t->index(['tenant_id', 'good', 'learn']);
            $t->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('text_ratings');
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('pricing'));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('unit_cost'));
    }
};
