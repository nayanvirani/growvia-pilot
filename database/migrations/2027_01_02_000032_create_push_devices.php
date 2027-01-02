<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A phone or browser that gets messages. The push service only hears "something is new". The words stay here.
        Schema::create('push_devices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('endpoint', 1000);
            $t->char('hash', 64)->unique();
            $t->string('name', 100);
            $t->json('kinds');
            $t->boolean('quiet')->default(true);
            $t->string('message', 300)->nullable();
            $t->string('link', 300)->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_devices');
    }
};
