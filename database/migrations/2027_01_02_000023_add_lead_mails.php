<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Approved messages that go out from the own mailbox of a workspace.
        Schema::create('lead_mails', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $t->foreignId('content_item_id')->nullable()->constrained()->nullOnDelete();
            $t->string('message_id', 190);
            $t->string('address', 190);
            $t->string('sender', 190);
            $t->string('name', 120);
            $t->string('subject', 250);
            $t->text('body');
            $t->string('status', 20)->default('waiting'); // waiting, sending, sent, answered, came_back, unsure, failed, cancelled
            $t->unsignedTinyInteger('tries')->default(0);
            $t->timestamp('send_at');
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'message_id']);
            $t->index(['status', 'send_at']);
            $t->index(['tenant_id', 'address']);
            $t->index(['lead_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_mails');
    }
};
