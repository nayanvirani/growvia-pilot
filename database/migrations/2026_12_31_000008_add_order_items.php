<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('order_id')->constrained()->cascadeOnDelete();
            // The shop's own product number: orders can arrive before their products do.
            $t->string('product_ref', 100)->nullable();
            $t->string('title');
            $t->unsignedInteger('quantity');
            $t->decimal('total', 14, 2)->default(0);
            $t->index(['tenant_id', 'product_ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};
