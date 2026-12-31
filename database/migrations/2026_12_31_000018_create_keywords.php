<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('keywords', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('research_project_id')->nullable()->constrained()->nullOnDelete();
            $t->string('word', 120);
            $t->string('theme', 120)->nullable();
            $t->boolean('hidden')->default(false); // The AI leaves it out.
            $t->timestamps();
            $t->unique(['tenant_id', 'word']);
        });
        // Words that earlier research already found.
        DB::table('research_projects')->where('status', 'complete')->whereNotNull('findings')->select(['id', 'tenant_id', 'findings'])->orderBy('id')->each(function ($p) {
            foreach (json_decode($p->findings, true)['keywords'] ?? [] as $group) {
                foreach ($group['words'] ?? [] as $word) {
                    $word = mb_substr(trim(mb_strtolower((string) $word)), 0, 120);
                    if ($word !== '') {
                        DB::table('keywords')->insertOrIgnore(['tenant_id' => $p->tenant_id, 'research_project_id' => $p->id, 'word' => $word, 'theme' => mb_substr((string) ($group['theme'] ?? ''), 0, 120) ?: null, 'created_at' => now(), 'updated_at' => now()]);
                    }
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('keywords');
    }
};
