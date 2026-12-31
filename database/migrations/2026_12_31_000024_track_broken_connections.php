<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['integrations', 'channel_accounts'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dateTime('failing_since')->nullable();
                $t->dateTime('told_at')->nullable();
                $t->dateTime('mailed_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['integrations', 'channel_accounts'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['failing_since', 'told_at', 'mailed_at']));
        }
    }
};
