<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_metrics', function (Blueprint $t) {
            $t->unsignedBigInteger('channel_account_id')->nullable()->change();
            $t->foreignId('store_id')->nullable()->constrained()->cascadeOnDelete(); // Figures from an uploaded report.
        });
        Schema::table('channel_accounts', fn (Blueprint $t) => $t->json('reports')->nullable()); // Ordered at the provider, not ready yet.
    }

    public function down(): void
    {
        DB::table('campaign_metrics')->whereNull('channel_account_id')->delete();
        Schema::table('channel_accounts', fn (Blueprint $t) => $t->dropColumn('reports'));
        Schema::table('campaign_metrics', function (Blueprint $t) {
            $t->dropConstrainedForeignId('store_id');
            $t->unsignedBigInteger('channel_account_id')->nullable(false)->change();
        });
    }
};
