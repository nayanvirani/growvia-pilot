<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $t) {
            $t->decimal('value', 14, 2)->nullable(); // What the order is or could be worth.
            $t->string('currency', 3)->nullable();
            $t->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('stage_at')->nullable();
            $t->index(['tenant_id', 'status', 'fit_score']);
        });
        DB::table('leads')->update(['stage_at' => DB::raw('updated_at')]);
        Schema::table('tenants', function (Blueprint $t) {
            $t->json('lead_weights')->nullable();
            $t->date('leads_scored_on')->nullable();
            $t->json('page_check')->nullable();
        });
        Schema::create('competitors', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->string('name', 120);
            $t->string('host', 190);
            $t->string('url', 255);
            $t->string('status', 10)->default('new'); // new, ok or failed
            $t->string('error', 300)->nullable();
            $t->string('delivery', 200)->nullable(); // Its own words about free delivery.
            $t->string('currency', 3)->nullable();
            $t->unsignedInteger('products')->nullable();
            $t->json('snapshot')->nullable();
            $t->timestamp('checked_at')->nullable();
            $t->timestamp('next_at')->nullable()->index();
            $t->timestamps();
            $t->unique(['tenant_id', 'host']);
        });
        Schema::create('competitor_changes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('competitor_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 10); // price, new, gone, delivery or article
            $t->string('title', 300);
            $t->string('compare', 300)->nullable(); // What the own shop has.
            $t->text('url')->nullable();
            $t->timestamps();
            $t->index(['tenant_id', 'id']);
        });
        Schema::create('page_checks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->nullable()->constrained()->cascadeOnDelete();
            $t->text('url');
            $t->string('title', 300)->nullable();
            $t->json('problems');
            $t->timestamps();
            $t->index(['tenant_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('page_checks');
        Schema::dropIfExists('competitor_changes');
        Schema::dropIfExists('competitors');
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn(['lead_weights', 'leads_scored_on', 'page_check']));
        Schema::table('leads', function (Blueprint $t) {
            $t->dropIndex(['tenant_id', 'status', 'fit_score']);
            $t->dropConstrainedForeignId('owner_id');
            $t->dropColumn(['value', 'currency', 'stage_at']);
        });
    }
};
