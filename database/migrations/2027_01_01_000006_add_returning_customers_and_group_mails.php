<?php

use App\Contacts\Buyer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A keyed fingerprint of the e-mail address. Orders never hold the address itself.
        Schema::table('orders', function (Blueprint $t) {
            $t->string('buyer', 40)->nullable();
            $t->index(['tenant_id', 'buyer', 'placed_at']);
        });
        Schema::table('contacts', function (Blueprint $t) {
            $t->string('buyer', 40)->nullable();
            $t->string('source', 10)->default('file'); // file, typed or shop
            $t->index(['tenant_id', 'buyer']);
        });
        DB::table('contacts')->select(['id', 'tenant_id', 'email'])->orderBy('id')->chunkById(500, function ($people) {
            foreach ($people as $c) {
                DB::table('contacts')->where('id', $c->id)->update(['buyer' => Buyer::key($c->tenant_id, $c->email)]);
            }
        });
        Schema::create('group_mails', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('content_item_id')->nullable()->constrained()->nullOnDelete();
            $t->string('kind', 20);
            $t->boolean('automatic')->default(false);
            $t->string('title');
            $t->string('url', 500)->nullable();
            $t->timestamps();
            $t->index(['tenant_id', 'kind', 'created_at']);
        });
        Schema::create('group_mail_people', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('group_mail_id')->constrained()->cascadeOnDelete();
            $t->string('buyer', 40);
            $t->boolean('held')->default(false); // Got no e-mail, to compare.
            $t->timestamp('created_at')->nullable();
            $t->unique(['group_mail_id', 'buyer']);
            $t->index(['tenant_id', 'buyer', 'created_at']);
        });
        Schema::create('auto_mails', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 20);
            $t->foreignId('content_item_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedSmallInteger('days');
            $t->boolean('active')->default(false);
            $t->string('problem')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'kind']);
        });
        Schema::create('baskets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('store_id')->constrained()->cascadeOnDelete();
            $t->string('external_id', 100);
            $t->string('buyer', 40);
            $t->timestamp('left_at');
            $t->timestamps();
            $t->unique(['store_id', 'external_id']);
            $t->index(['tenant_id', 'left_at']);
        });
    }

    public function down(): void
    {
        foreach (['baskets', 'auto_mails', 'group_mail_people', 'group_mails'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('contacts', function (Blueprint $t) {
            $t->dropIndex(['tenant_id', 'buyer']);
            $t->dropColumn(['buyer', 'source']);
        });
        Schema::table('orders', function (Blueprint $t) {
            $t->dropIndex(['tenant_id', 'buyer', 'placed_at']);
            $t->dropColumn('buyer');
        });
    }
};
