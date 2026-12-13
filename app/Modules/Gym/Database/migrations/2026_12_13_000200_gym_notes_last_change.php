<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «ملاحظات الفريق»: everyone edits a problem and changes its status (owner's decision, 2026-12-13), signed in or from the
 * public link. Who changed it last is kept: a staff member (changed_by, source panel) or the public link (source public
 * and a keyed hash of the address, shown nowhere). Only the managers see it, as a small line. Existing notes have none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_notes', function (Blueprint $table) {
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('changed_source', 10)->nullable();
            $table->string('changed_ip_hash', 64)->nullable();
            $table->timestamp('changed_at')->nullable();
        });

        DB::statement("ALTER TABLE gym_notes ADD CONSTRAINT gym_notes_changed_source CHECK (changed_source IS NULL OR changed_source IN ('panel', 'public'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE gym_notes DROP CONSTRAINT IF EXISTS gym_notes_changed_source');
        Schema::table('gym_notes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('changed_by');
            $table->dropColumn(['changed_source', 'changed_ip_hash', 'changed_at']);
        });
    }
};
