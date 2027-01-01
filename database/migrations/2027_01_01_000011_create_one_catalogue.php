<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The same product on several channels shares one number: the id of the product it was matched with first.
        Schema::table('products', function (Blueprint $t) {
            $t->unsignedBigInteger('same_as')->nullable();
            $t->index(['tenant_id', 'same_as']);
        });
        // A set takes its stock and cost from the products inside.
        Schema::create('set_parts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->foreignId('part_id')->constrained('products')->cascadeOnDelete();
            $t->unsignedSmallInteger('quantity');
            $t->unique(['product_id', 'part_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('set_parts');
        Schema::table('products', function (Blueprint $t) {
            $t->dropIndex(['tenant_id', 'same_as']);
            $t->dropColumn('same_as');
        });
    }
};
