<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A package is personal training or nutrition (owner's decision, 2026-12-01): sold the same way, to a coach or a
 * nutritionist, and each earns its own commission rate. Every package before this is training.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_pt_packages', function (Blueprint $table) {
            $table->string('service', 12)->default('training'); // training|nutrition
        });
    }

    public function down(): void
    {
        Schema::table('gym_pt_packages', function (Blueprint $table) {
            $table->dropColumn('service');
        });
    }
};
