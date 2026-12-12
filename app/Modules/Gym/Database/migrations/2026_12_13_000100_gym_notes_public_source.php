<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «ملاحظات الفريق» open at the website's /note (owner's decision, 2026-12-12): where a problem came from — the panel
 * (a signed-in staff member, its author kept) or the public link (no author) — and, for the public link, a keyed hash of
 * the sender's address for tracing abuse. The hash is shown nowhere. Existing notes all came from the panel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_notes', function (Blueprint $table) {
            $table->string('source', 10)->default('panel');
            $table->string('ip_hash', 64)->nullable();
        });

        DB::statement("ALTER TABLE gym_notes ADD CONSTRAINT gym_notes_source CHECK (source IN ('panel', 'public'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE gym_notes DROP CONSTRAINT IF EXISTS gym_notes_source');
        Schema::table('gym_notes', function (Blueprint $table) {
            $table->dropColumn(['source', 'ip_hash']);
        });
    }
};
