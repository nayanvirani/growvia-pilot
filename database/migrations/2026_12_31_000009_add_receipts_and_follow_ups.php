<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', fn (Blueprint $t) => $t->text('billing_details')->nullable());
        Schema::table('tasks', fn (Blueprint $t) => $t->foreignId('lead_id')->nullable()->constrained()->cascadeOnDelete());
        Schema::create('lead_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('type', 20);
            $t->string('text', 1000)->nullable();
            $t->timestamp('created_at');
            $t->index(['lead_id', 'id']);
        });
        // Tasks made before this knew their company only by its address in the app.
        DB::table('tasks')->where('type', 'outreach')->whereNull('lead_id')->orderBy('id')->each(function ($task) {
            $lead = preg_match('#^/leads/(\d+)$#', (string) $task->link, $m) ? DB::table('leads')->where(['id' => $m[1], 'tenant_id' => $task->tenant_id])->value('id') : null;
            if ($lead) {
                DB::table('tasks')->where('id', $task->id)->update(['lead_id' => $lead]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_events');
        Schema::table('tasks', fn (Blueprint $t) => $t->dropConstrainedForeignId('lead_id'));
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('billing_details'));
    }
};
