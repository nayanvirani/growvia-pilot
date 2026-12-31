<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The most AI credits a client workspace may use in a month. Empty: as many as the agency has.
        Schema::table('tenants', fn (Blueprint $t) => $t->unsignedInteger('credit_limit')->nullable());
    }

    public function down(): void
    {
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('credit_limit'));
    }
};
