<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The WhatsApp assistant (owner's decision, 2026-11-28): buttons and lists that answer a customer and take her to a
 * membership and its payment link. Adds only: where the assistant is with this chat (her language, the step, the plan
 * chosen), and until when it stays quiet because a person is answering.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->json('assistant')->nullable();
            $table->timestamp('assistant_paused_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn(['assistant', 'assistant_paused_until']);
        });
    }
};
