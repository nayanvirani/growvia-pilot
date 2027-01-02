<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Something tried on paper: what was entered, and the three outcomes counted that day.
        Schema::create('scenarios', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 10); // price, ads, delivery, launch or country
            $t->string('title', 250);
            $t->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $t->json('input');
            $t->json('result');
            $t->char('currency', 3);
            $t->string('status', 10)->default('saved'); // saved, started or done
            $t->date('started_on')->nullable();
            $t->date('check_on')->nullable();
            $t->decimal('after', 14, 2)->nullable(); // What really stayed in the 30 days.
            $t->string('came', 10)->nullable(); // in, less or more
            $t->string('note', 300)->nullable();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
            $t->index(['tenant_id', 'status', 'check_on']);
        });
        // Sales to reach in one month: of everything, of one shop or of one product. With a plan when somebody started one.
        Schema::create('targets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->date('month'); // The first day.
            $t->foreignId('store_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->nullable()->constrained()->cascadeOnDelete();
            $t->decimal('amount', 14, 2);
            $t->char('currency', 3);
            $t->json('plan')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamps();
            $t->index(['tenant_id', 'month']);
        });
        // Changes that belong together get one answer.
        Schema::table('approvals', function (Blueprint $t) {
            $t->string('bundle', 20)->nullable();
            $t->index(['tenant_id', 'bundle']);
        });
    }

    public function down(): void
    {
        Schema::table('approvals', function (Blueprint $t) {
            $t->dropIndex(['tenant_id', 'bundle']);
            $t->dropColumn('bundle');
        });
        Schema::dropIfExists('targets');
        Schema::dropIfExists('scenarios');
    }
};
