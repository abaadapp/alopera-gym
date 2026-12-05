<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff on the door device (owner's decision, 2026-12-05): a command is for a member or for a staff member's account.
 * Adds only a nullable column beside member_id; nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_device_commands', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('member_id')->constrained('users')->nullOnDelete();
            $table->index(['tenant_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('gym_device_commands', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'user_id']);
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
