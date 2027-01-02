<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What an offer says besides the price: fewest pieces, days to deliver, and whether somebody saw the quality.
        Schema::table('documents', fn (Blueprint $t) => $t->json('terms')->nullable());
        // What the owner ordered, written down by hand. The app itself never orders anything.
        Schema::create('purchases', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->string('supplier', 150);
            $t->string('what', 200);
            $t->date('ordered_on');
            $t->date('promised_on')->nullable();
            $t->date('came_on')->nullable();
            $t->timestamps();
            $t->index(['tenant_id', 'ordered_on']);
        });
        Schema::create('launches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('idea_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('product_id')->nullable()->constrained()->nullOnDelete(); // Chosen once it is in the shop.
            $t->string('name', 150);
            $t->json('input'); // price, cost, pieces, ads, expect, days
            $t->json('result');
            $t->json('steps');
            $t->char('currency', 3);
            $t->string('status', 10)->default('plan'); // plan, running or done
            $t->date('start_on'); // First day of selling.
            $t->json('looked')->nullable(); // What was sold after 14 and 30 days.
            $t->timestamps();
            $t->index(['tenant_id', 'status']);
        });
        // What the owner found out about a country: cost and days of a parcel, duty, price level, papers.
        Schema::create('countries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->char('code', 2);
            $t->decimal('delivery', 12, 2)->nullable();
            $t->unsignedSmallInteger('days')->nullable();
            $t->decimal('duty', 5, 2)->nullable();
            $t->smallInteger('dearer')->nullable(); // Price there compared with home, in percent.
            $t->string('papers', 10)->nullable(); // clear, open or hard
            $t->string('note', 500)->nullable();
            $t->string('source', 300)->nullable();
            $t->date('looked_on')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('countries');
        Schema::dropIfExists('launches');
        Schema::dropIfExists('purchases');
        Schema::table('documents', fn (Blueprint $t) => $t->dropColumn('terms'));
    }
};
