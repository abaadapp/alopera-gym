<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The club's catalogue (owner's request, 2026-12-02): a plan may be an offer sold only between two dates
 * (offer_starts_on, offer_ends_on; either may be left open), and it belongs to a group on the website (category:
 * MembershipPlan::CATEGORIES). Every plan before this is a regular plan with no window. Plans of N hours
 * (duration_unit «hour») need no column: duration_unit is a string already.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_membership_plans', function (Blueprint $table) {
            $table->string('category', 30)->default('regular');
            $table->date('offer_starts_on')->nullable();
            $table->date('offer_ends_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gym_membership_plans', function (Blueprint $table) {
            $table->dropColumn(['category', 'offer_starts_on', 'offer_ends_on']);
        });
    }
};
