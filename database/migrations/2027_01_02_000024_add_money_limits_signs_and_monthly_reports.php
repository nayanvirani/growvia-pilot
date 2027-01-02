<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_user', function (Blueprint $t) {
            $t->decimal('spend_limit', 14, 2)->nullable(); // The most one approval of this person may cost. Null: no limit.
            $t->string('spend_currency', 3)->nullable();
        });
        Schema::table('icps', fn (Blueprint $t) => $t->json('signals')->nullable());
        Schema::table('reports', fn (Blueprint $t) => $t->string('kind', 10)->default('week')); // week or month
        Schema::table('tenants', function (Blueprint $t) {
            $t->boolean('monthly_report')->default(true);
            $t->date('last_month_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenant_user', fn (Blueprint $t) => $t->dropColumn(['spend_limit', 'spend_currency']));
        Schema::table('icps', fn (Blueprint $t) => $t->dropColumn('signals'));
        Schema::table('reports', fn (Blueprint $t) => $t->dropColumn('kind'));
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn(['monthly_report', 'last_month_on']));
    }
};
