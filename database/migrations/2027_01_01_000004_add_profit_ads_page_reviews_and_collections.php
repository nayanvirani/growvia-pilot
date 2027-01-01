<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', fn (Blueprint $t) => $t->json('ads')->nullable()); // Planned spending, and the warnings already told.
        Schema::table('products', function (Blueprint $t) {
            $t->json('collections')->nullable();
            $t->unsignedInteger('page_views')->nullable(); // Of the last 30 days, from Google Analytics.
        });
        Schema::create('page_reviews', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->unique()->constrained()->cascadeOnDelete();
            $t->json('findings');
            $t->timestamp('checked_at');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('page_reviews');
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn(['collections', 'page_views']));
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('ads'));
    }
};
