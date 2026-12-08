<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Urdu side of the website (#280): the club's plans, programs, trainers and packages in Urdu, beside the English
 * columns. New nullable columns only; a field without Urdu shows its English, then its Arabic (SiteLanguage::pick).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_membership_plans', function (Blueprint $table) {
            $table->string('name_ur')->nullable();
            $table->text('description_ur')->nullable();
            $table->json('features_ur')->nullable();
        });
        Schema::table('gym_programs', function (Blueprint $table) {
            $table->string('name_ur')->nullable();
            $table->text('description_ur')->nullable();
        });
        Schema::table('gym_trainers', function (Blueprint $table) {
            $table->string('name_ur')->nullable();
            $table->string('title_ur', 120)->nullable();
            $table->text('bio_ur')->nullable();
            $table->json('specialties_ur')->nullable();
        });
        Schema::table('gym_pt_packages', function (Blueprint $table) {
            $table->string('name_ur')->nullable();
            $table->text('description_ur')->nullable();
            $table->json('features_ur')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gym_membership_plans', fn (Blueprint $table) => $table->dropColumn(['name_ur', 'description_ur', 'features_ur']));
        Schema::table('gym_programs', fn (Blueprint $table) => $table->dropColumn(['name_ur', 'description_ur']));
        Schema::table('gym_trainers', fn (Blueprint $table) => $table->dropColumn(['name_ur', 'title_ur', 'bio_ur', 'specialties_ur']));
        Schema::table('gym_pt_packages', fn (Blueprint $table) => $table->dropColumn(['name_ur', 'description_ur', 'features_ur']));
    }
};
