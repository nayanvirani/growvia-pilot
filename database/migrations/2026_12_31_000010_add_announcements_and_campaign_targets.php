<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('admin_id')->nullable()->constrained()->nullOnDelete();
            $t->string('title', 120);
            $t->text('body');
            $t->string('link', 500)->nullable();
            $t->string('tone', 10)->default('info');
            $t->json('plan_ids')->nullable(); // Null: every workspace.
            $t->date('ends_on');
            $t->boolean('email')->default(false);
            $t->unsignedInteger('emailed')->nullable();
            $t->timestamp('withdrawn_at')->nullable();
            $t->timestamps();
            $t->index('ends_on');
        });
        Schema::create('announcement_reads', function (Blueprint $t) {
            $t->foreignId('announcement_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->timestamp('read_at');
            $t->primary(['announcement_id', 'user_id']);
        });
        Schema::table('campaigns', function (Blueprint $t) {
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->string('target_metric', 20)->nullable();
            $t->decimal('target_value', 14, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('campaigns', fn (Blueprint $t) => $t->dropColumn(['starts_on', 'ends_on', 'target_metric', 'target_value']));
        Schema::dropIfExists('announcement_reads');
        Schema::dropIfExists('announcements');
    }
};
