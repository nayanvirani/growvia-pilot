<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pictures', function (Blueprint $t) {
            $t->string('name', 190)->nullable();
            $t->string('maker', 190)->nullable(); // Who took or drew it
            $t->string('rights', 10)->nullable(); // own, allowed or limited. Null for what nobody said.
            $t->string('rights_note', 300)->nullable(); // Where it may be used
            $t->date('rights_until')->nullable();
        });
        Schema::table('tenants', fn (Blueprint $t) => $t->json('sells')->nullable()); // Where they sell today
        Schema::create('ad_words', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('channel_account_id')->constrained()->cascadeOnDelete();
            $t->string('campaign', 250);
            $t->string('word', 250); // What people typed before they pressed the ad
            $t->unsignedInteger('clicks');
            $t->decimal('spend', 14, 2);
            $t->decimal('results', 12, 2);
            $t->string('currency', 3)->nullable();
            $t->index(['tenant_id', 'spend']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_words');
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('sells'));
        Schema::table('pictures', fn (Blueprint $t) => $t->dropColumn(['name', 'maker', 'rights', 'rights_note', 'rights_until']));
    }
};
