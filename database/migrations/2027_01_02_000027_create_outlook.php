<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('decisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->string('key', 150)->nullable(); // The chance it comes from.
            $t->string('title', 300);
            $t->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $t->json('options')->nullable();
            $t->string('choice', 200)->nullable(); // Null for "no".
            $t->string('why', 500)->nullable();
            $t->decimal('low', 14, 2)->nullable(); // What it should bring.
            $t->decimal('high', 14, 2)->nullable();
            $t->char('currency', 3)->nullable();
            $t->decimal('before', 14, 2)->nullable(); // Sales of the product in the 30 days before.
            $t->decimal('after', 14, 2)->nullable();
            $t->string('result', 10)->nullable(); // better, same or worse
            $t->string('note', 300)->nullable();
            $t->string('status', 10); // waiting, done or no
            $t->date('check_on')->nullable();
            $t->foreignId('task_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
            $t->index(['tenant_id', 'status', 'check_on']);
            $t->index(['tenant_id', 'key']);
        });
        Schema::create('cash_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->string('name', 120);
            $t->decimal('amount', 14, 2); // Below zero: money that goes out.
            $t->date('day');
            $t->string('every', 10)->default('once'); // once, week or month
            $t->timestamps();
            $t->index(['tenant_id', 'day']);
        });
        Schema::create('ideas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 10); // product or niche
            $t->string('name', 150);
            $t->string('why', 600)->nullable();
            $t->string('source', 5); // ai or you
            $t->unsignedTinyInteger('fits')->nullable(); // 1 to 5
            $t->decimal('cost', 12, 2)->nullable();
            $t->decimal('price', 12, 2)->nullable();
            $t->string('status', 10)->default('open'); // open, planned or no
            $t->timestamps();
            $t->index(['tenant_id', 'status']);
        });
        // Days until ordered pieces arrive, limits for warnings, and the money in the bank.
        Schema::table('tenants', fn (Blueprint $t) => $t->json('outlook')->nullable());
    }

    public function down(): void
    {
        Schema::dropIfExists('ideas');
        Schema::dropIfExists('cash_entries');
        Schema::dropIfExists('decisions');
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('outlook'));
    }
};
