<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Published texts are never changed, so it stays clear what somebody agreed to.
        Schema::create('legal_texts', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 10); // terms or privacy
            $t->mediumText('body');
            $t->boolean('ask_again'); // People who agreed to an earlier text have to agree to this one too.
            $t->foreignId('admin_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('published_at');
            $t->index(['kind', 'id']);
        });
        Schema::create('legal_acceptances', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('legal_text_id')->constrained()->cascadeOnDelete();
            $t->timestamp('accepted_at');
            $t->primary(['user_id', 'legal_text_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_acceptances');
        Schema::dropIfExists('legal_texts');
    }
};
