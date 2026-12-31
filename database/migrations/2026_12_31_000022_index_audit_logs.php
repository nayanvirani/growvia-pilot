<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', fn (Blueprint $t) => $t->index(['tenant_id', 'created_at']));
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $t) {
            $t->index('tenant_id', 'audit_logs_tenant_only'); // MySQL needs an index for the foreign key.
            $t->dropIndex(['tenant_id', 'created_at']);
        });
    }
};
