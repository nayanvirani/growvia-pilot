<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enquiries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->string('source', 20);
            $t->string('external_id', 64);
            $t->string('kind', 20)->nullable();
            $t->string('company', 190)->nullable();
            $t->text('name')->nullable();
            $t->text('email')->nullable();
            $t->text('phone')->nullable();
            $t->string('city', 120)->nullable();
            $t->string('country', 80)->nullable();
            $t->string('product', 250)->nullable();
            $t->text('text');
            $t->unsignedTinyInteger('score')->default(0);
            $t->json('reasons')->nullable();
            $t->string('status', 20)->default('new');
            $t->text('answer')->nullable();
            $t->json('to_check')->nullable();
            $t->timestamp('answered_at')->nullable();
            $t->timestamp('received_at');
            $t->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
            $t->unique(['tenant_id', 'source', 'external_id']);
            $t->index(['tenant_id', 'status', 'score']);
        });
        Schema::table('tenants', fn (Blueprint $t) => $t->string('form_key', 40)->nullable()->unique());
    }

    public function down(): void
    {
        Schema::dropIfExists('enquiries');
        Schema::table('tenants', function (Blueprint $t) {
            $t->dropUnique(['form_key']);
            $t->dropColumn('form_key');
        });
    }
};
