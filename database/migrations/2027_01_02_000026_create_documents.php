<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('kind', 10); // invoice or offer
            $t->string('name', 200);
            $t->string('status', 10)->default('check'); // check, used or dropped
            $t->string('supplier', 150)->nullable();
            $t->string('number', 60)->nullable();
            $t->string('currency', 3);
            $t->decimal('tax', 14, 2)->nullable();
            $t->decimal('total', 14, 2)->nullable();
            $t->date('dated_on')->nullable();
            $t->date('due_on')->nullable();
            $t->date('paid_on')->nullable();
            $t->json('lines');
            $t->json('doubts')->nullable(); // Names of what a person has to look at.
            $t->timestamps();
            $t->index(['tenant_id', 'status']);
        });
        Schema::table('shop_facts', function (Blueprint $t) {
            $t->string('kind', 10)->default('fact'); // fact, goal or decision
            $t->date('good_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documents');
        Schema::table('shop_facts', fn (Blueprint $t) => $t->dropColumn(['kind', 'good_until']));
    }
};
