<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_comments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('content_item_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->text('text');
            $t->timestamps();
        });
        Schema::create('content_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('content_item_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // Who replaced it.
            $t->string('reason', 10); // edit, rewrite or restore
            $t->string('title');
            $t->longText('body')->nullable();
            $t->json('meta')->nullable();
            $t->json('questions')->nullable();
            $t->timestamps();
        });
        Schema::table('products', fn (Blueprint $t) => $t->timestamp('stock_warned_at')->nullable());
        Schema::table('research_projects', function (Blueprint $t) {
            $t->timestamp('repeat_at')->nullable()->index(); // Empty: it does not repeat.
            $t->json('changes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('research_projects', function (Blueprint $t) {
            $t->dropIndex(['repeat_at']);
            $t->dropColumn(['repeat_at', 'changes']);
        });
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('stock_warned_at'));
        Schema::dropIfExists('content_versions');
        Schema::dropIfExists('content_comments');
    }
};
