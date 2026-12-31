<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('experiments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('campaign_id')->nullable()->constrained()->nullOnDelete(); // What was learned outlives the campaign.
            $t->foreignId('task_id')->nullable()->constrained()->nullOnDelete();
            $t->string('idea', 250);
            $t->string('how', 1000)->nullable();
            $t->string('watch', 120)->nullable();
            $t->string('status', 10)->default('idea'); // idea, running or done
            $t->date('ends_on')->nullable();
            $t->string('result', 10)->nullable(); // better, same or worse
            $t->string('learned', 500)->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
            $t->index(['tenant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('experiments');
    }
};
