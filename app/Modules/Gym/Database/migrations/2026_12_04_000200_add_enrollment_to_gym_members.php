<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A new member comes in once to have the face and the fingerprint taken on the door device; reception then confirms
 * it (تفعيل المشترك) and the member leaves the «الجدد» list. Who confirmed it and when is kept. Members already
 * registered when this arrives come in through the door today, so they count as done.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_members', function (Blueprint $table) {
            $table->timestamp('enrolled_at')->nullable();
            $table->foreignId('enrolled_by')->nullable()->constrained('users')->nullOnDelete();
        });

        DB::table('gym_members')->update(['enrolled_at' => DB::raw('COALESCE(created_at, NOW())')]);

        Schema::table('gym_members', function (Blueprint $table) {
            $table->index(['tenant_id', 'enrolled_at']);
        });
    }

    public function down(): void
    {
        Schema::table('gym_members', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'enrolled_at']);
            $table->dropConstrainedForeignId('enrolled_by');
            $table->dropColumn('enrolled_at');
        });
    }
};
