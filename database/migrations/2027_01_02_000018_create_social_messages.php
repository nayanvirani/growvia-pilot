<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('channel_account_id')->constrained()->cascadeOnDelete();
            $t->foreignId('content_item_id')->nullable()->constrained()->nullOnDelete();
            $t->string('target', 100); // The Page or Instagram account that was written to
            $t->string('network', 12);
            $t->string('kind', 10); // comment or message
            $t->string('external_id', 190);
            $t->text('person')->nullable(); // Encrypted number for the answer. A name is never saved.
            $t->text('text'); // Encrypted
            $t->string('post', 250)->nullable();
            $t->string('url', 500)->nullable();
            $t->string('status', 10)->default('open'); // open, asked, answered, hidden
            $t->text('answer')->nullable();
            $t->timestamp('received_at');
            $t->timestamp('answered_at')->nullable();
            $t->timestamps();
            $t->unique(['channel_account_id', 'external_id']);
            $t->index(['tenant_id', 'status', 'received_at']);
        });
        Schema::table('content_items', fn (Blueprint $t) => $t->json('results')->nullable()); // Likes, comments and reach of a published post
    }

    public function down(): void
    {
        Schema::table('content_items', fn (Blueprint $t) => $t->dropColumn('results'));
        Schema::dropIfExists('social_messages');
    }
};
