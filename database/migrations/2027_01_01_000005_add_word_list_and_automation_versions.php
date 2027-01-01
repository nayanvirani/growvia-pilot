<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brand_profiles', fn (Blueprint $t) => $t->json('words')->nullable()); // How own words are called in other languages.
        Schema::table('workflows', function (Blueprint $t) {
            $t->unsignedInteger('version')->default(0);
            $t->json('draft')->nullable();
            $t->text('hook')->nullable(); // Encrypted: the secret part of the address another system calls.
        });
        Schema::table('workflow_runs', fn (Blueprint $t) => $t->unsignedTinyInteger('tries')->default(0));
        Schema::create('workflow_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('workflow_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('number');
            $t->json('data');
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
            $t->unique(['workflow_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_versions');
        Schema::table('workflow_runs', fn (Blueprint $t) => $t->dropColumn('tries'));
        Schema::table('workflows', fn (Blueprint $t) => $t->dropColumn(['version', 'draft', 'hook']));
        Schema::table('brand_profiles', fn (Blueprint $t) => $t->dropColumn('words'));
    }
};
