<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // live: read and changed through a connection. file: known only from uploads.
        Schema::table('stores', fn (Blueprint $t) => $t->string('mode', 4)->default('live'));
        DB::table('stores')->whereIn('platform', ['csv', 'web'])->update(['mode' => 'file']);
        // What the marketplace itself charged. Null: not known, so the rates of the owner count.
        Schema::table('orders', function (Blueprint $t) {
            $t->decimal('fee', 14, 2)->nullable();
            $t->decimal('delivery', 14, 2)->nullable();
        });
        Schema::create('report_uploads', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('store_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('kind', 10);
            $t->string('file', 190);
            $t->json('columns'); // Heading => meaning, so that next month matches by itself.
            $t->unsignedInteger('saved');
            $t->unsignedInteger('left_out')->default(0);
            $t->date('from')->nullable();
            $t->date('to')->nullable();
            $t->timestamps();
            $t->index(['tenant_id', 'id']);
        });
        Schema::create('product_returns', function (Blueprint $t) {
            $this->owned($t);
            $t->string('external_id', 190);
            $t->string('product_ref', 190)->nullable();
            $t->string('title');
            $t->unsignedInteger('quantity')->default(1);
            $t->string('reason')->nullable();
            $t->decimal('amount', 14, 2)->nullable(); // Null: the order already leaves this money out.
            $t->date('returned_on')->nullable();
            $t->unique(['store_id', 'external_id']);
            $t->index(['tenant_id', 'returned_on']);
        });
        Schema::create('listing_figures', function (Blueprint $t) {
            $this->owned($t);
            $t->string('kind', 7); // product or word
            $t->string('name', 190); // Product code, or what buyers typed
            $t->string('title')->nullable();
            $t->date('from');
            $t->date('to');
            $t->unsignedBigInteger('shown')->nullable();
            $t->unsignedBigInteger('opened')->nullable();
            $t->unsignedBigInteger('bought')->nullable();
            $t->index(['tenant_id', 'kind', 'to']);
        });
        Schema::create('reviews', function (Blueprint $t) {
            $this->owned($t);
            $t->string('external_id', 190);
            $t->string('product_ref', 190)->nullable();
            $t->string('title')->nullable();
            $t->unsignedTinyInteger('stars')->nullable();
            $t->text('text')->nullable();
            $t->json('topics')->nullable();
            $t->text('answer')->nullable();
            $t->timestamp('answered_at')->nullable();
            $t->date('written_on')->nullable();
            $t->timestamps();
            $t->unique(['store_id', 'external_id']);
            $t->index(['tenant_id', 'written_on']);
        });
    }

    private function owned(Blueprint $t): void
    {
        $t->id();
        $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
        $t->foreignId('store_id')->constrained()->cascadeOnDelete();
    }

    public function down(): void
    {
        foreach (['reviews', 'listing_figures', 'product_returns', 'report_uploads'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn(['fee', 'delivery']));
        Schema::table('stores', fn (Blueprint $t) => $t->dropColumn('mode'));
    }
};
