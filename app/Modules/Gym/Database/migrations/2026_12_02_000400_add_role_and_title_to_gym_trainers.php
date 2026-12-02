<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The team is trainers and nutritionists (owner's request, 2026-12-02): each member of the team has a role, and a job
 * title the website shows under her name, in Arabic and optionally English. New columns only: every existing record
 * keeps working as a trainer, its default role, with no title.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_trainers', function (Blueprint $table) {
            $table->string('role', 20)->default('trainer'); // trainer|nutritionist (Trainer::ROLES)
            $table->string('title', 120)->nullable();
            $table->string('title_en', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gym_trainers', function (Blueprint $table) {
            $table->dropColumn(['role', 'title', 'title_en']);
        });
    }
};
