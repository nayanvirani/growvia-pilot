<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', fn (Blueprint $t) => $t->string('credits_told', 20)->nullable()); // The last warning: month and how bad
        Schema::table('tenant_user', fn (Blueprint $t) => $t->unsignedInteger('credit_limit')->nullable()); // AI credits one person may use in a month
        Schema::table('brand_profiles', fn (Blueprint $t) => $t->json('colors')->nullable());
        Schema::table('approvals', function (Blueprint $t) {
            $t->json('proof')->nullable();
            $t->string('asked', 500)->nullable(); // What the reviewer wants to know
            $t->timestamp('asked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('approvals', fn (Blueprint $t) => $t->dropColumn(['proof', 'asked', 'asked_at']));
        Schema::table('brand_profiles', fn (Blueprint $t) => $t->dropColumn('colors'));
        Schema::table('tenant_user', fn (Blueprint $t) => $t->dropColumn('credit_limit'));
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('credits_told'));
    }
};
