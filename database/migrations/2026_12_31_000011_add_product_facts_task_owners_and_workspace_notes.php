<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->json('facts')->nullable();    // Confirmed by a person. The AI may use them.
            $t->json('not_true')->nullable(); // A person said no. The AI must not say them again.
        });
        Schema::table('tasks', fn (Blueprint $t) => $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete());
        Schema::create('workspace_notes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('admin_id')->nullable()->constrained()->nullOnDelete();
            $t->text('text');
            $t->date('remind_on')->nullable();
            $t->timestamps();
            $t->index('remind_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_notes');
        Schema::table('tasks', fn (Blueprint $t) => $t->dropConstrainedForeignId('user_id'));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn(['facts', 'not_true']));
    }
};
