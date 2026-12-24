<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A desk gift sent without the recipient's own message (owner's decision, 2026-12-24): when, and by which staff
 * member, it was recorded that the giver checked the number with them and that the recipient agrees to be written to.
 * Kept apart from phone_verified_at, which only her own message sets.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_gift_memberships', function (Blueprint $table) {
            $table->timestamp('recipient_consent_at')->nullable();
            $table->foreignId('recipient_consent_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('gym_gift_memberships', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recipient_consent_by');
            $table->dropColumn('recipient_consent_at');
        });
    }
};
