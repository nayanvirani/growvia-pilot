<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('approvals', function (Blueprint $t) {
            $t->json('original')->nullable();
            $t->timestamp('undone_at')->nullable();
        });
        Schema::table('tenants', function (Blueprint $t) {
            $t->boolean('approval_reminder')->default(true);
            $t->timestamp('approvals_reminded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('approvals', fn (Blueprint $t) => $t->dropColumn(['original', 'undone_at']));
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn(['approval_reminder', 'approvals_reminded_at']));
    }
};
