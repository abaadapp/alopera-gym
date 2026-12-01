<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A bank transfer is proved before it counts (owner's decision, 2026-12-01): a salary payout from a bank account waits
 * for the transfer receipt, then for approval, and only then is posted and the salaries paid. Every payout before
 * this was posted when made: approved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_payroll_payouts', function (Blueprint $table) {
            $table->string('status', 20)->default('approved'); // awaiting_receipt|pending_approval|approved
            $table->string('receipt_path')->nullable();
            $table->string('receipt_name')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
        });
        DB::table('gym_payroll_payouts')->whereNull('approved_at')->update(['approved_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('gym_payroll_payouts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['status', 'receipt_path', 'receipt_name', 'approved_at']);
        });
    }
};
