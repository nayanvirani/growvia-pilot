<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('problems', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->string('key', 150); // What it is about, so the same problem is found again.
            $t->string('size', 10); // high or watch
            $t->string('text', 600);
            $t->string('link', 200)->nullable();
            $t->string('status', 10)->default('open'); // open, given, solved, ignored or gone
            $t->foreignId('task_id')->nullable()->constrained()->nullOnDelete();
            $t->string('note', 300)->nullable();
            $t->unsignedSmallInteger('times')->default(1);
            $t->timestamp('seen_at');
            $t->timestamp('closed_at')->nullable();
            $t->date('check_on')->nullable(); // Solved by a person: on this day it is looked at again.
            $t->timestamps();
            $t->unique(['tenant_id', 'key']);
            $t->index(['tenant_id', 'status']);
        });
        Schema::table('tenants', fn (Blueprint $t) => $t->string('problem_level', 10)->default('normal')); // less, normal or more
    }

    public function down(): void
    {
        Schema::dropIfExists('problems');
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('problem_level'));
    }
};
