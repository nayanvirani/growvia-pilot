<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->string('name', 120);
            $t->json('products'); // Product ids
            $t->decimal('percent', 5, 2);
            $t->date('starts_on');
            $t->date('ends_on');
            $t->decimal('ads', 14, 2)->nullable();
            $t->json('prices')->nullable(); // Product id => price before the offer
            $t->string('status', 20)->default('draft');
            $t->timestamps();
            $t->index(['tenant_id', 'ends_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promotions');
    }
};
