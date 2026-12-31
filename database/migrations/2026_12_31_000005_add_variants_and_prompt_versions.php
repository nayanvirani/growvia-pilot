<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const VERSIONED = ['ai_usages', 'content_items', 'provider_checks'];

    public function up(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->json('options')->nullable());
        foreach (self::VERSIONED as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->string('prompt_version', 12)->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('options'));
        foreach (self::VERSIONED as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('prompt_version'));
        }
    }
};
