<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('month_figures', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->string('month', 7); // 2026-12
            $t->json('typed')->nullable(); // What somebody entered. It counts before our own numbers.
            $t->json('counted')->nullable(); // What the app counted, kept for when old orders are deleted.
            $t->timestamps();
            $t->unique(['tenant_id', 'month']);
        });
        Schema::table('tenants', fn (Blueprint $t) => $t->json('progress')->nullable()); // Starting month, currency and targets
    }

    public function down(): void
    {
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('progress'));
        Schema::dropIfExists('month_figures');
    }
};
