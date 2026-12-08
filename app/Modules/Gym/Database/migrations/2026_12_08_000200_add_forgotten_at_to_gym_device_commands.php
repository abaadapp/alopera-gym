<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «حذف من الجهاز» (owner's decision, 2026-12-08): when every door device has deleted the person, the system forgets
 * their device number and marks that round's delete commands with the time. What the cards show about the person
 * (enrollment, suspend) starts after the latest marked delete. A nullable column; every existing command stays as it
 * was (null).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_device_commands', function (Blueprint $table) {
            $table->timestamp('forgotten_at')->nullable()->after('finished_at');
        });
    }

    public function down(): void
    {
        Schema::table('gym_device_commands', function (Blueprint $table) {
            $table->dropColumn('forgotten_at');
        });
    }
};
