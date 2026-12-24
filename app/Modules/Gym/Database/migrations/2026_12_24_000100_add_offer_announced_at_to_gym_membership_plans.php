<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When an offer was announced on WhatsApp to the members who agreed to marketing messages (OfferAnnouncer, owner's
 * request 2026-12-24): once per offer period. Null: not announced (yet).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_membership_plans', function (Blueprint $table) {
            $table->timestamp('offer_announced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gym_membership_plans', function (Blueprint $table) {
            $table->dropColumn('offer_announced_at');
        });
    }
};
