<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function account(Blueprint $t): void
    {
        $t->id();
        $t->string('name');
        $t->string('email')->unique();
        $t->string('password');
        $t->text('two_factor_secret')->nullable();
        $t->text('two_factor_recovery_codes')->nullable();
        $t->timestamp('two_factor_confirmed_at')->nullable();
        $t->unsignedBigInteger('two_factor_last_step')->nullable();
        $t->rememberToken();
        $t->timestamps();
    }

    public function up(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $this->account($t);
            $t->timestamp('email_verified_at')->nullable();
        });
        Schema::create('admins', function (Blueprint $t) {
            $this->account($t);
            $t->boolean('active')->default(true);
            $t->timestamp('last_login_at')->nullable();
        });
        Schema::create('password_reset_tokens', function (Blueprint $t) {
            $t->string('email')->primary();
            $t->string('token');
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('sessions', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->foreignId('user_id')->nullable()->index();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->longText('payload');
            $t->integer('last_activity')->index();
        });
        Schema::create('admin_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('admin_id')->nullable()->constrained()->nullOnDelete();
            $t->string('action');
            $t->string('target')->nullable();
            $t->json('metadata')->nullable();
            $t->timestamps();
        });

        // One row per settings group: an encrypted JSON object of config path => value.
        Schema::create('platform_settings', function (Blueprint $t) {
            $t->string('group')->primary();
            $t->longText('values');
            $t->timestamps();
        });

        // AI and e-mail providers in the order they are used.
        Schema::create('service_providers', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 10);
            $t->string('driver', 40);
            $t->string('name');
            $t->text('config');
            $t->boolean('enabled')->default(true);
            $t->unsignedInteger('position')->default(0);
            $t->unsignedInteger('daily_limit')->nullable();
            $t->unsignedInteger('monthly_limit')->nullable();
            $t->unsignedInteger('minute_limit')->nullable();
            $t->decimal('monthly_budget', 10, 2)->nullable();
            $t->timestamp('resting_until')->nullable();
            $t->string('rest_reason')->nullable();
            $t->text('last_error')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamps();
            $t->index(['kind', 'enabled', 'position']);
        });
        Schema::create('provider_usage', function (Blueprint $t) {
            $t->id();
            $t->foreignId('service_provider_id')->constrained()->cascadeOnDelete();
            $t->date('day');
            $t->unsignedInteger('requests')->default(0);
            $t->decimal('cost', 12, 6)->default(0);
            $t->unique(['service_provider_id', 'day']);
        });
        Schema::create('provider_events', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 10);
            $t->string('message');
            $t->timestamp('created_at')->nullable();
            $t->index(['kind', 'id']);
        });

        Schema::create('plans', function (Blueprint $t) {
            $t->id();
            $t->string('slug')->unique();
            $t->string('name');
            $t->unsignedInteger('price_inr')->nullable();
            $t->string('description')->nullable();
            $t->json('limits');
            $t->unsignedInteger('sort')->default(0);
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        foreach ([
            ['starter', 'Starter', 999, 'One store with core listing and content help', [1, 100, 50, 2, 2]],
            ['growth', 'Growth', 2999, 'Lead research, automations and reports', [3, 500, 500, 10, 5]],
            ['pro', 'Pro', 7999, 'More credits, a bigger team and more automations', [10, 2000, 3000, 50, 20]],
            ['agency', 'Agency', null, 'Many client workspaces and large usage', [50, 10000, 20000, 200, 100]],
        ] as $i => [$slug, $name, $price, $description, $limits]) {
            DB::table('plans')->insert(['slug' => $slug, 'name' => $name, 'price_inr' => $price, 'description' => $description, 'sort' => $i, 'created_at' => now(), 'updated_at' => now(), 'limits' => json_encode(array_combine(['stores', 'ai_credits', 'leads', 'workflows', 'members'], $limits))]);
        }
    }

    public function down(): void
    {
        foreach (['plans', 'provider_events', 'provider_usage', 'service_providers', 'platform_settings', 'admin_logs', 'sessions', 'password_reset_tokens', 'admins', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
