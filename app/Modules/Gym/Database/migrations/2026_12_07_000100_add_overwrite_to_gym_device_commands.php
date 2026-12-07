<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «إعادة تعيين البصمة» (owner's decision, 2026-12-07): a face or finger command that writes over what the device holds
 * (OVERWRITE=1). A boolean with a default; every existing command stays as it was (false).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_device_commands', function (Blueprint $table) {
            $table->boolean('overwrite')->default(false)->after('pin');
        });
    }

    public function down(): void
    {
        Schema::table('gym_device_commands', function (Blueprint $table) {
            $table->dropColumn('overwrite');
        });
    }
};
