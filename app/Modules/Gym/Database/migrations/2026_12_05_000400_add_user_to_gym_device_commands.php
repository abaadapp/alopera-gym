<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff on the door devices: an owner or a user is put on the device and has their face and finger taken as a member
 * does, by their sign-in account. A command is then for a member, for a user, or for the device itself.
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
