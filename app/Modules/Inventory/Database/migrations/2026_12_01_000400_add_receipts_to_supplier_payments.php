<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A bank transfer is proved before it counts (owner's decision, 2026-12-01): a supplier payment from a bank account
 * waits for the transfer receipt, then for approval, and only then is posted and taken off the bill. Every payment
 * before this was posted when made: approved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_payments', function (Blueprint $table) {
            $table->string('status', 20)->default('approved'); // awaiting_receipt|pending_approval|approved
            $table->string('receipt_path')->nullable();
            $table->string('receipt_name')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
        });
        DB::table('supplier_payments')->whereNull('approved_at')->update(['approved_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('supplier_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['status', 'receipt_path', 'receipt_name', 'approved_at']);
        });
    }
};
