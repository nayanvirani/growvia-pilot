<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $t) {
            $t->string('script_key', 32)->nullable()->unique(); // Names the workspace in the shop's page. It is public.
            $t->timestamp('script_seen_at')->nullable();
        });
        Schema::table('orders', function (Blueprint $t) {
            $t->string('visit', 32)->nullable(); // Fingerprint of the random number of a browser, only with a running test.
            $t->index(['tenant_id', 'visit']);
        });
        Schema::create('split_tests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->string('what', 10); // title or note
            $t->string('old', 255);
            $t->string('new', 255);
            $t->string('status', 10)->default('draft'); // draft, running or done
            $t->unsignedInteger('needed')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->timestamp('missed_at')->nullable(); // The old title was not found on the page.
            $t->string('kept', 3)->nullable(); // old or new
            $t->string('ended_by', 10)->nullable(); // person, worse or time
            $t->timestamp('told_at')->nullable();
            $t->json('result')->nullable();
            $t->timestamps();
            $t->index(['tenant_id', 'status']);
        });
        Schema::create('split_visitors', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('split_test_id')->constrained()->cascadeOnDelete();
            $t->string('visitor', 32);
            $t->boolean('new_page');
            $t->string('order_ref', 30)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['split_test_id', 'visitor']);
            $t->index(['tenant_id', 'visitor']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('split_visitors');
        Schema::dropIfExists('split_tests');
        Schema::table('orders', function (Blueprint $t) {
            $t->dropIndex(['tenant_id', 'visit']);
            $t->dropColumn('visit');
        });
        Schema::table('tenants', function (Blueprint $t) {
            $t->dropUnique(['script_key']);
            $t->dropColumn(['script_key', 'script_seen_at']);
        });
    }
};
