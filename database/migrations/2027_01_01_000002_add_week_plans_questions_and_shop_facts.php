<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_facts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->nullable()->constrained()->cascadeOnDelete(); // A question about one product.
            $t->string('topic', 20);
            $t->string('question', 300)->nullable();
            $t->string('text', 600)->nullable();
            $t->string('status', 10)->default('confirmed'); // asked, check or confirmed
            $t->string('source', 250)->nullable();
            $t->string('confirmed_by', 120)->nullable();
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamps();
            $t->index(['tenant_id', 'status']);
        });
        Schema::create('week_plans', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->date('starts_on');
            $t->boolean('first')->default(false);
            $t->string('headline', 500);
            $t->json('tasks');
            $t->json('source')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'starts_on']);
        });
        Schema::create('questions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('question', 500);
            $t->json('answer');
            $t->timestamps();
            $t->index(['tenant_id', 'id']);
        });
        Schema::table('tenants', function (Blueprint $t) {
            $t->string('kind', 12)->nullable(); // shop, export, marketplace or agency
            $t->json('goals')->nullable(); // For a month: sales, leads and listings.
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_facts');
        Schema::dropIfExists('week_plans');
        Schema::dropIfExists('questions');
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn(['kind', 'goals']));
    }
};
