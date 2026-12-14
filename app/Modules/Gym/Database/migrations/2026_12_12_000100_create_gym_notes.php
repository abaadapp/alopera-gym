<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «ملاحظات الفريق» (/note, owner's request 2026-12-12): the team's problems in four sections, each with its status.
 * Deleting is final (and in the audit trail). The section and status lists are held by the database too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gym_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('section', 20);
            $table->string('body', 1000);
            $table->string('status', 20)->default('new');
            // Grows with every change: the board's poll compares it (TeamNoteController::version).
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('status_changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('status_changed_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'section']);
        });

        DB::statement("ALTER TABLE gym_notes ADD CONSTRAINT gym_notes_section CHECK (section IN ('admin', 'reception', 'nutrition', 'training'))");
        DB::statement("ALTER TABLE gym_notes ADD CONSTRAINT gym_notes_status CHECK (status IN ('new', 'in_progress', 'solved', 'postponed'))");
        DB::statement('ALTER TABLE gym_notes ADD CONSTRAINT gym_notes_body CHECK (length(btrim(body)) > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_notes');
    }
};
