<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_errors', function (Blueprint $t) {
            $t->id();
            $t->char('hash', 40)->unique(); // The same problem at the same place is one row.
            $t->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete(); // Where it happened last.
            $t->string('kind', 10); // web, job, command or browser
            $t->string('type', 190);
            $t->string('message', 500);
            $t->string('place', 250)->nullable();
            $t->string('page', 250)->nullable();
            $t->text('trace')->nullable();
            $t->unsignedInteger('times')->default(1);
            $t->timestamp('first_at');
            $t->timestamp('last_at')->index();
            $t->timestamp('solved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_errors');
    }
};
