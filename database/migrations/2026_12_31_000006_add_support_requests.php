<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('kind', 20);
            $t->string('status', 20)->default('open');
            $t->foreignId('plan_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedSmallInteger('months')->nullable();
            $t->unsignedInteger('credits')->nullable();
            $t->decimal('amount', 12, 2)->nullable();
            $t->string('currency', 3)->nullable();
            $t->string('method', 20)->nullable();
            $t->string('reference', 120)->nullable();
            $t->date('paid_on')->nullable();
            $t->text('message')->nullable();
            $t->text('answer')->nullable();
            $t->foreignId('answered_by')->nullable()->constrained('admins')->nullOnDelete();
            $t->timestamp('answered_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'id']);
            $t->index(['tenant_id', 'id']);
        });
        Schema::table('users', fn (Blueprint $t) => $t->string('pending_email', 190)->nullable());
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('pending_email'));
        Schema::dropIfExists('support_requests');
    }
};
