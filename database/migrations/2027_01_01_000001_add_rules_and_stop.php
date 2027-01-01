<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $t) {
            $t->timestamp('stopped_at')->nullable();
            $t->string('stopped_by', 120)->nullable();
            $t->json('features')->nullable(); // Switches a super admin set for this customer only.
        });
        Schema::table('approvals', function (Blueprint $t) {
            $t->unsignedTinyInteger('risk')->default(2);
            $t->text('reason')->nullable();
            $t->timestamp('later_until')->nullable();
            $t->timestamp('held_at')->nullable(); // Approved, but everything was stopped when its turn came.
        });
        DB::table('approvals')->whereIn('action_type', ['publish_product', 'restore_product', 'send_outreach'])->orWhere('needs', 'mailchimp')->update(['risk' => 3]);
        DB::table('approvals')->where('action_type', 'approve_content')->update(['risk' => 1]);
    }

    public function down(): void
    {
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn(['stopped_at', 'stopped_by', 'features']));
        Schema::table('approvals', fn (Blueprint $t) => $t->dropColumn(['risk', 'reason', 'later_until', 'held_at']));
    }
};
