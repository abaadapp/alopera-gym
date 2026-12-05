<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «إيقاف مؤقت» on the door device: the member stays on it with their face and finger, but it lets them in no more
 * until «إعادة التفعيل». Who suspended them and when is kept; empty means not suspended.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_members', function (Blueprint $table) {
            $table->timestamp('device_suspended_at')->nullable();
            $table->foreignId('device_suspended_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('gym_members', function (Blueprint $table) {
            $table->dropConstrainedForeignId('device_suspended_by');
            $table->dropColumn('device_suspended_at');
        });
    }
};
