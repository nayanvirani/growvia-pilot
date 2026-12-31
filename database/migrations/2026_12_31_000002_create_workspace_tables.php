<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A table that belongs to one workspace. */
    private function owned(string $name, callable $columns): void
    {
        Schema::create($name, function (Blueprint $t) use ($columns) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $columns($t);
            $t->timestamps();
        });
    }

    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('slug')->unique();
            $t->string('timezone')->default('Asia/Kolkata');
            $t->foreignId('plan_id')->constrained();
            $t->string('status')->default('active');
            $t->string('shop_url')->nullable();
            $t->json('profile')->nullable();
            $t->json('agent')->nullable();
            $t->boolean('weekly_report')->default(true);
            $t->date('last_report_on')->nullable();
            $t->timestamp('agent_next_at')->nullable();
            $t->timestamp('onboarded_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tenant_user', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('role', 20);
            $t->timestamps();
            $t->unique(['tenant_id', 'user_id']);
        });
        $this->owned('invitations', function (Blueprint $t) {
            $t->string('email');
            $t->string('role', 20);
            $t->string('token_hash', 64)->unique();
            $t->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('expires_at');
            $t->timestamp('accepted_at')->nullable();
        });

        /* ---------- billing: one payment row covers one cycle, the subscription is derived from them ---------- */
        $this->owned('payments', function (Blueprint $t) {
            $t->foreignId('plan_id')->constrained();
            $t->foreignId('recorded_by')->nullable()->constrained('admins')->nullOnDelete();
            $t->decimal('amount', 14, 2);
            $t->string('currency', 3)->default('INR');
            $t->string('method', 30);
            $t->string('reference')->nullable();
            $t->date('paid_on')->index();
            $t->date('cycle_start');
            $t->date('cycle_end');
            $t->text('note')->nullable();
            $t->timestamp('voided_at')->nullable();
            $t->string('void_reason')->nullable();
            $t->index(['tenant_id', 'cycle_start']);
        });
        $this->owned('subscriptions', function (Blueprint $t) {
            $t->unique('tenant_id');
            $t->foreignId('plan_id')->constrained();
            $t->foreignId('trial_plan_id')->nullable()->constrained('plans');
            $t->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $t->string('status', 20)->default('trialing')->index();
            $t->timestamp('trial_ends_at')->nullable();
            $t->timestamp('period_start')->nullable();
            $t->timestamp('period_end')->nullable();
            $t->timestamp('next_change_at')->nullable()->index();
            $t->timestamp('reminded_for')->nullable();
        });

        /* ---------- stores ---------- */
        $this->owned('stores', function (Blueprint $t) {
            $t->string('platform', 20);
            $t->string('name');
            $t->string('domain')->nullable();
            $t->string('currency', 3)->default('INR');
            $t->string('status', 20)->default('connected');
            $t->timestamp('last_synced_at')->nullable();
            $t->index(['tenant_id', 'status']);
        });
        $this->owned('integrations', function (Blueprint $t) {
            $t->uuid('uuid')->unique();
            $t->foreignId('store_id')->unique()->constrained()->cascadeOnDelete();
            $t->json('scopes')->nullable();
            $t->text('credentials')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->string('health', 20)->default('unknown');
            $t->text('last_error')->nullable();
            $t->timestamp('checked_at')->nullable();
        });
        $this->owned('sync_runs', function (Blueprint $t) {
            $t->foreignId('store_id')->constrained()->cascadeOnDelete();
            $t->string('resource', 20);
            $t->string('status', 20)->default('queued');
            $t->boolean('initial')->default(false);
            $t->text('cursor')->nullable();
            $t->timestamp('since')->nullable();
            $t->unsignedInteger('processed')->default(0);
            $t->string('error_type', 20)->nullable();
            $t->text('error')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->index(['store_id', 'resource', 'status']);
        });
        $this->owned('webhook_events', function (Blueprint $t) {
            $t->foreignId('integration_id')->constrained()->cascadeOnDelete();
            $t->string('delivery_id');
            $t->string('topic');
            $t->json('payload')->nullable();
            $t->string('status', 20)->default('received');
            $t->unique(['integration_id', 'delivery_id']);
            $t->index('created_at');
        });
        $this->owned('products', function (Blueprint $t) {
            $t->foreignId('store_id')->constrained()->cascadeOnDelete();
            $t->string('external_id');
            $t->string('sku')->nullable();
            $t->string('title');
            $t->text('description')->nullable();
            $t->string('meta_title')->nullable();
            $t->text('meta_description')->nullable();
            $t->decimal('price', 14, 2)->nullable();
            $t->string('currency', 3)->nullable();
            $t->integer('stock')->nullable();
            $t->string('status', 20)->default('active');
            $t->text('url')->nullable();
            $t->json('images')->nullable();
            $t->json('specs')->nullable();
            $t->unsignedInteger('variants')->default(0);
            $t->unsignedTinyInteger('score')->default(0);
            $t->unique(['store_id', 'external_id']);
            $t->index(['tenant_id', 'score']);
        });
        $this->owned('orders', function (Blueprint $t) {
            $t->foreignId('store_id')->constrained()->cascadeOnDelete();
            $t->string('external_id');
            $t->decimal('total', 14, 2)->default(0);
            $t->string('currency', 3);
            $t->string('status', 30);
            $t->timestamp('placed_at')->nullable();
            $t->unique(['store_id', 'external_id']);
            $t->index(['tenant_id', 'placed_at']);
        });

        /* ---------- marketing channels ---------- */
        $this->owned('channel_accounts', function (Blueprint $t) {
            $t->string('provider', 20);
            $t->string('external_id');
            $t->string('name');
            $t->text('credentials')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->json('options')->nullable();
            $t->json('selected')->nullable();
            $t->string('status', 20)->default('connected');
            $t->text('last_error')->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->unique(['tenant_id', 'provider', 'external_id']);
        });
        $this->owned('campaign_metrics', function (Blueprint $t) {
            $t->foreignId('channel_account_id')->constrained()->cascadeOnDelete();
            $t->string('source', 30);
            $t->string('campaign_name');
            $t->json('figures');
        });

        /* ---------- research, leads, content ---------- */
        $this->owned('brand_profiles', function (Blueprint $t) {
            $t->unique('tenant_id');
            $t->text('tone')->nullable();
            $t->text('audience')->nullable();
            $t->json('approved_claims')->nullable();
            $t->json('banned_phrases')->nullable();
            $t->text('visual_guidelines')->nullable();
            $t->text('logo_url')->nullable();
        });
        $this->owned('research_projects', function (Blueprint $t) {
            $t->string('title');
            $t->string('category');
            $t->string('country');
            $t->text('question')->nullable();
            $t->json('source_urls')->nullable();
            $t->json('sources')->nullable();
            $t->json('findings')->nullable();
            $t->string('status', 20)->default('draft');
            $t->text('error')->nullable();
            $t->timestamp('researched_at')->nullable();
        });
        $this->owned('icps', function (Blueprint $t) {
            $t->string('name');
            $t->string('product_category');
            $t->json('keywords')->nullable();
            $t->json('countries')->nullable();
            $t->json('business_types')->nullable();
            $t->string('company_size')->nullable();
            $t->text('use_case')->nullable();
            $t->json('exclusions')->nullable();
        });
        $this->owned('leads', function (Blueprint $t) {
            $t->foreignId('icp_id')->nullable()->constrained()->nullOnDelete();
            $t->string('company');
            $t->text('website')->nullable();
            $t->string('dedupe_key');
            $t->string('country')->nullable();
            $t->string('business_type')->nullable();
            $t->string('contact_channel')->nullable();
            $t->text('description')->nullable();
            $t->unsignedTinyInteger('fit_score')->default(0);
            $t->json('score_reasons')->nullable();
            $t->string('status', 20)->default('new');
            $t->text('notes')->nullable();
            $t->unique(['tenant_id', 'dedupe_key']);
            $t->index(['tenant_id', 'fit_score']);
        });
        $this->owned('lead_sources', function (Blueprint $t) {
            $t->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $t->string('type', 20);
            $t->text('source_url');
            $t->timestamp('collected_at');
            $t->json('evidence')->nullable();
        });
        $this->owned('suppressions', function (Blueprint $t) {
            $t->string('dedupe_key');
            $t->string('reason')->nullable();
            $t->unique(['tenant_id', 'dedupe_key']);
        });
        $this->owned('campaigns', function (Blueprint $t) {
            $t->string('name');
            $t->string('channel', 60);
            $t->text('objective');
            $t->decimal('budget_limit', 14, 2)->nullable();
            $t->string('currency', 3)->default('INR');
            $t->string('status', 20)->default('draft');
            $t->text('landing_url')->nullable();
            $t->json('utm')->nullable();
            $t->json('plan')->nullable();
        });

        /* ---------- the AI agent ---------- */
        $this->owned('agent_runs', function (Blueprint $t) {
            $t->string('kind', 20);
            $t->string('title');
            $t->text('goal')->nullable();
            $t->json('input')->nullable();
            $t->json('steps');
            $t->json('state')->nullable();
            $t->string('status', 20)->default('queued');
            $t->unsignedInteger('max_credits')->default(40);
            $t->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->index(['tenant_id', 'id']);
            $t->index('status');
        });
        $this->owned('content_items', function (Blueprint $t) {
            $t->foreignId('campaign_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('agent_run_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('type', 30);
            $t->string('channel', 60)->nullable();
            $t->string('title');
            $t->text('body')->nullable();
            $t->json('meta')->nullable();
            $t->json('warnings')->nullable();
            $t->json('questions')->nullable();
            $t->string('status', 20)->default('draft');
            $t->json('destination')->nullable();
            $t->text('external_url')->nullable();
            $t->timestamp('scheduled_at')->nullable();
            $t->timestamp('due_notified_at')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->index(['tenant_id', 'status']);
            $t->index(['status', 'scheduled_at']);
        });
        $this->owned('approvals', function (Blueprint $t) {
            $t->string('action_type', 30);
            $t->string('title');
            $t->json('payload');
            $t->string('needs', 20)->nullable();
            $t->foreignId('content_item_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('status', 20)->default('pending');
            $t->text('note')->nullable();
            $t->text('error')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamp('executed_at')->nullable();
            $t->index(['tenant_id', 'status']);
        });

        /* ---------- daily work ---------- */
        $this->owned('tasks', function (Blueprint $t) {
            $t->string('title');
            $t->text('details')->nullable();
            $t->string('type', 20)->default('general');
            $t->string('status', 20)->default('open');
            $t->date('due_on')->nullable();
            $t->string('link')->nullable();
            $t->index(['tenant_id', 'status', 'due_on']);
        });
        $this->owned('alerts', function (Blueprint $t) {
            $t->string('level', 20)->default('info');
            $t->string('message');
            $t->string('link')->nullable();
            $t->timestamp('read_at')->nullable();
        });
        $this->owned('workflows', function (Blueprint $t) {
            $t->string('name');
            $t->string('trigger', 40);
            $t->json('trigger_config')->nullable();
            $t->json('steps');
            $t->string('status', 20)->default('paused');
            $t->unsignedInteger('daily_limit')->default(50);
            $t->timestamp('next_run_at')->nullable();
            $t->index(['tenant_id', 'trigger', 'status']);
        });
        $this->owned('workflow_runs', function (Blueprint $t) {
            $t->foreignId('workflow_id')->constrained()->cascadeOnDelete();
            $t->string('event_key');
            $t->string('status', 20)->default('queued');
            $t->json('context')->nullable();
            $t->json('steps');
            $t->json('log')->nullable();
            $t->unsignedInteger('step')->default(0);
            $t->text('error')->nullable();
            $t->timestamp('resume_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->unique(['workflow_id', 'event_key']);
            $t->index(['status', 'resume_at']);
        });
        $this->owned('ai_usages', function (Blueprint $t) {
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('agent_run_id')->nullable()->constrained()->nullOnDelete();
            $t->string('provider', 60)->nullable();
            $t->string('model')->nullable();
            $t->string('task', 40);
            $t->string('status', 20)->default('reserved');
            $t->unsignedInteger('credits')->default(1);
            $t->unsignedInteger('input_tokens')->default(0);
            $t->unsignedInteger('output_tokens')->default(0);
            $t->decimal('cost', 12, 6)->default(0);
            $t->index(['tenant_id', 'created_at']);
            $t->index('created_at');
        });
        $this->owned('reports', function (Blueprint $t) {
            $t->date('period_start');
            $t->date('period_end');
            $t->json('metrics');
            $t->json('summary')->nullable();
        });
        $this->owned('audit_logs', function (Blueprint $t) {
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('actor_name')->nullable();
            $t->string('action');
            $t->string('target')->nullable();
            $t->json('metadata')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['audit_logs', 'reports', 'ai_usages', 'workflow_runs', 'workflows', 'alerts', 'tasks', 'approvals', 'content_items', 'agent_runs', 'campaigns', 'suppressions', 'lead_sources', 'leads', 'icps', 'research_projects', 'brand_profiles', 'campaign_metrics', 'channel_accounts', 'orders', 'products', 'webhook_events', 'sync_runs', 'integrations', 'stores', 'subscriptions', 'payments', 'invitations', 'tenant_user', 'tenants'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
