<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $t) {
            // Client workspaces of an agency share its plan and limits.
            $t->foreignId('parent_id')->nullable()->constrained('tenants')->restrictOnDelete();
            $t->json('branding')->nullable();
            // Top-up credits taken so far. Kept as a counter, so deleting old AI records cannot give credits back.
            $t->unsignedInteger('extra_used')->default(0);
        });
        Schema::table('ai_usages', function (Blueprint $t) {
            $t->unsignedInteger('topup')->default(0); // How many of the credits came from a top-up.
        });
        Schema::create('credit_topups', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('recorded_by')->nullable()->constrained('admins')->nullOnDelete();
            $t->unsignedInteger('credits');
            $t->decimal('amount', 14, 2);
            $t->string('currency', 3)->default('INR');
            $t->string('method', 30);
            $t->string('reference')->nullable();
            $t->date('paid_on')->index();
            $t->text('note')->nullable();
            $t->timestamp('voided_at')->nullable();
            $t->string('void_reason')->nullable();
            $t->timestamps();
        });
        Schema::create('pictures', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('content_item_id')->nullable()->constrained()->nullOnDelete();
            $t->string('token', 40)->unique();
            $t->string('source', 10); // "ai" or "photo"
            $t->text('prompt')->nullable();
            $t->string('provider', 80)->nullable();
            $t->json('sizes');
            $t->timestamps();
        });
        Schema::create('contacts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->string('email', 190);
            $t->string('name')->nullable();
            $t->string('country', 80)->nullable();
            $t->string('status', 20)->default('no_consent'); // subscribed, no_consent or unsubscribed
            $t->timestamp('consent_at')->nullable();
            $t->unsignedInteger('orders')->default(0);
            $t->string('sent_to')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'email']);
            $t->index(['tenant_id', 'status']);
        });
        Schema::create('provider_checks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('service_provider_id')->constrained()->cascadeOnDelete();
            $t->string('model')->nullable();
            $t->string('status', 20)->default('running');
            $t->unsignedInteger('passed')->default(0);
            $t->unsignedInteger('total')->default(0);
            $t->json('results')->nullable();
            $t->timestamps();
        });
        foreach (DB::table('plans')->get(['id', 'slug', 'limits']) as $plan) {
            $agency = $plan->slug === 'agency';
            DB::table('plans')->where('id', $plan->id)->update(['limits' => json_encode(json_decode($plan->limits, true) + ['workspaces' => $agency ? 25 : 0, 'white_label' => $agency ? 1 : 0])]);
        }
    }

    public function down(): void
    {
        foreach (['provider_checks', 'contacts', 'pictures', 'credit_topups'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('ai_usages', fn (Blueprint $t) => $t->dropColumn('topup'));
        Schema::table('tenants', function (Blueprint $t) {
            $t->dropConstrainedForeignId('parent_id');
            $t->dropColumn(['branding', 'extra_used']);
        });
    }
};
