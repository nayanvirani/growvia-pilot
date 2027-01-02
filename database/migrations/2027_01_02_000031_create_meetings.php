<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Only what was found, each with its own words from the notes. The notes themselves are not kept.
        Schema::create('meetings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('name', 150);
            $t->date('held_on');
            $t->json('found');
            $t->timestamps();
            $t->index(['tenant_id', 'held_on']);
        });
        // What a platform allows sellers and apps to do, read and dated by a super admin.
        Schema::create('platform_rules', function (Blueprint $t) {
            $t->id();
            $t->string('platform', 30)->index();
            $t->string('text', 400);
            $t->string('source', 500);
            $t->date('checked_on');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_rules');
        Schema::dropIfExists('meetings');
    }
};
