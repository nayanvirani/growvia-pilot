<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('search_figures', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('channel_account_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 4); // word or page
            $t->string('name', 500);
            $t->unsignedInteger('clicks');
            $t->unsignedInteger('views');
            $t->decimal('position', 6, 1); // 1 is the first place
            $t->unsignedInteger('clicks_before')->nullable();
            $t->decimal('position_before', 6, 1)->nullable();
            $t->timestamp('read_at')->nullable();
            $t->index(['tenant_id', 'kind', 'views']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_figures');
    }
};
