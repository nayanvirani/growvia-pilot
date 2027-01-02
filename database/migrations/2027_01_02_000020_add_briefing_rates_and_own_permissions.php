<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $t) {
            $t->string('daily_brief', 10)->default('home'); // off, home, ai
            $t->boolean('daily_brief_mail')->default(false);
            $t->json('briefing')->nullable();
        });
        Schema::table('tenant_user', fn (Blueprint $t) => $t->json('abilities')->nullable()); // Empty: those of the role.
        Schema::table('icps', fn (Blueprint $t) => $t->unsignedInteger('min_order')->nullable());
    }

    public function down(): void
    {
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn(['daily_brief', 'daily_brief_mail', 'briefing']));
        Schema::table('tenant_user', fn (Blueprint $t) => $t->dropColumn('abilities'));
        Schema::table('icps', fn (Blueprint $t) => $t->dropColumn('min_order'));
    }
};
