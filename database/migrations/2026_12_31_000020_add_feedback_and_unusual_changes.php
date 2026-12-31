<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feedback', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedTinyInteger('score'); // 1 to 5
            $t->unsignedSmallInteger('hours_saved')->nullable(); // Per week, as the person guessed.
            $t->string('would_pay', 10)->nullable();
            $t->text('missing')->nullable();
            $t->timestamps();
            $t->index('created_at');
        });
        Schema::table('users', fn (Blueprint $t) => $t->timestamp('feedback_at')->nullable()); // Last answered or put off.
        Schema::table('tenants', fn (Blueprint $t) => $t->json('unusual')->nullable());
        // What the platform spent on winning customers, typed by a super admin.
        Schema::create('winning_costs', function (Blueprint $t) {
            $t->id();
            $t->string('month', 7);
            $t->string('currency', 3);
            $t->decimal('amount', 14, 2);
            $t->timestamps();
            $t->unique(['month', 'currency']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('winning_costs');
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('unusual'));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('feedback_at'));
        Schema::dropIfExists('feedback');
    }
};
