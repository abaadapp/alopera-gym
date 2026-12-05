<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A program can be on the public timetable without being one of the club's programs on the site (client request,
 * 2026-12-02): Step, Zumba… are classes on the schedule, while the programs section lists only «اللياقة والأجهزة»,
 * «التدريب الشخصي» and «التغذية». Every program before this keeps showing where it did.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_programs', function (Blueprint $table) {
            $table->boolean('in_programs_section')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('gym_programs', function (Blueprint $table) {
            $table->dropColumn('in_programs_section');
        });
    }
};
