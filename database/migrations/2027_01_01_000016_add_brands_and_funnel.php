<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->string('brand', 120)->nullable();
            $t->index(['tenant_id', 'brand']);
        });
        Schema::table('channel_accounts', fn (Blueprint $t) => $t->json('funnel')->nullable());
        DB::table('products')->whereNotNull('specs')->select(['id', 'specs'])->chunkById(500, function ($rows) {
            foreach ($rows as $r) {
                foreach ((array) json_decode($r->specs, true) as $s) {
                    if (in_array(mb_strtolower($s['name'] ?? ''), ['brand', 'vendor'], true) && is_scalar($s['value'] ?? null) && trim((string) $s['value']) !== '') {
                        DB::table('products')->where('id', $r->id)->update(['brand' => mb_substr(trim((string) $s['value']), 0, 120)]);
                        break;
                    }
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->dropIndex(['tenant_id', 'brand']);
            $t->dropColumn('brand');
        });
        Schema::table('channel_accounts', fn (Blueprint $t) => $t->dropColumn('funnel'));
    }
};
