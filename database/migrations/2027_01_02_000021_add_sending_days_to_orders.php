<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DAYS = ['send_by', 'sent_at', 'arrive_by', 'arrived_at', 'cancelled_at'];

    public function up(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            foreach (self::DAYS as $day) {
                $t->timestamp($day)->nullable();
            }
        });
        Schema::table('tenants', fn (Blueprint $t) => $t->unsignedTinyInteger('send_days')->nullable());
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn(self::DAYS));
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('send_days'));
    }
};
