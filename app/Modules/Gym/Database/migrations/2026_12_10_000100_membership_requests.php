<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Subscription operations (2026-12-10): a new member's membership waits for her first day (starts_on_activation — false
 * for every membership already sold, so none of them moves), and the approval requests staff send when they lack the
 * permission (one open request per membership).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_memberships', function (Blueprint $table) {
            $table->boolean('starts_on_activation')->default(false);
        });

        Schema::create('gym_membership_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('gym_members')->cascadeOnDelete();
            $table->foreignId('membership_id')->constrained('gym_memberships')->cascadeOnDelete();
            $table->string('type', 12); // upgrade|start_date
            $table->string('status', 12); // pending|approved|done|rejected|withdrawn
            $table->json('data');
            $table->decimal('difference', 12, 3)->default(0);
            $table->string('reason');
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note')->nullable();
            $table->foreignId('result_membership_id')->nullable()->constrained('gym_memberships')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'member_id']);
        });
        DB::statement("CREATE UNIQUE INDEX gym_membership_requests_one_open ON gym_membership_requests (membership_id) WHERE status IN ('pending', 'approved')");
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_membership_requests');
        Schema::table('gym_memberships', function (Blueprint $table) {
            $table->dropColumn('starts_on_activation');
        });
    }
};
