<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One health questionnaire, the same everywhere (owner's decision, 2026-12-10; App\Modules\Gym\Support\HealthQuestions).
 * The answers are kept on the member, encrypted like her health notes (a text column holding the encrypted JSON), with
 * when and where she last answered (reception | website | link). Nullable: every member registered before has none,
 * and nothing is filled in for them. A payment link sent for a new member from «اشتراك جديد» asks her to answer
 * herself before paying (health_required), and records when she did (health_confirmed_at).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_members', function (Blueprint $table) {
            $table->text('health_answers')->nullable();
            $table->timestamp('health_answered_at')->nullable();
            $table->string('health_source', 20)->nullable();
        });

        Schema::table('gym_membership_checkouts', function (Blueprint $table) {
            $table->boolean('health_required')->default(false);
            $table->timestamp('health_confirmed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gym_membership_checkouts', function (Blueprint $table) {
            $table->dropColumn(['health_required', 'health_confirmed_at']);
        });

        Schema::table('gym_members', function (Blueprint $table) {
            $table->dropColumn(['health_answers', 'health_answered_at', 'health_source']);
        });
    }
};
