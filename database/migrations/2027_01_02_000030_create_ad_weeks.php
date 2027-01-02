<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ad figures are replaced at every sync. The weeks are kept, so that a slow decline can be seen.
        Schema::create('ad_weeks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->string('source', 30);
            $t->string('name');
            $t->char('mark', 32); // Fingerprint of source and name, for the unique key.
            $t->date('week'); // Monday
            $t->unsignedBigInteger('views');
            $t->unsignedBigInteger('clicks');
            $t->decimal('seen', 6, 2)->nullable(); // How often each person saw it. Only Meta says this.
            $t->unique(['tenant_id', 'mark', 'week']);
        });
        Schema::table('channel_accounts', fn (Blueprint $t) => $t->json('origins')->nullable()); // Where buyers came from, as Google Analytics saw it.
        Schema::table('competitors', function (Blueprint $t) {
            $t->string('offer', 200)->nullable();
            $t->string('says', 300)->nullable(); // The sentence its home page gives about itself.
        });
    }

    public function down(): void
    {
        Schema::table('competitors', fn (Blueprint $t) => $t->dropColumn(['offer', 'says']));
        Schema::table('channel_accounts', fn (Blueprint $t) => $t->dropColumn('origins'));
        Schema::dropIfExists('ad_weeks');
    }
};
