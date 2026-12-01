<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Loyalty points (owner's decision, 2026-12-01): earned on what a member pays for (memberships, renewals, packages,
 * products), turned into a discount code of her own, and lost when they expire. Each movement is a row; an earning
 * keeps what is left of it, spent and expired oldest first. The member keeps her balance for the lists.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gym_loyalty_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('gym_members')->cascadeOnDelete();
            $table->string('kind', 10); // earn|redeem|expire|reverse|adjust
            $table->integer('points'); // + earned or added, − spent, expired or taken back
            $table->integer('remaining')->default(0); // of an earning: what is left to spend
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->foreignId('coupon_id')->nullable()->constrained('gym_coupons')->nullOnDelete();
            $table->date('expires_on')->nullable();
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['member_id', 'kind']);
        });
        // One earning per invoice, and one taking back.
        DB::statement("CREATE UNIQUE INDEX gym_loyalty_one_per_invoice ON gym_loyalty_entries (tenant_id, invoice_id, kind) WHERE invoice_id IS NOT NULL AND kind IN ('earn', 'reverse')");

        Schema::table('gym_members', function (Blueprint $table) {
            $table->integer('loyalty_points')->default(0);
        });
        Schema::table('gym_coupons', function (Blueprint $table) {
            // A member's own code. No foreign key: coupons are restored before members (TenantTables' order).
            $table->unsignedBigInteger('member_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('gym_coupons', fn (Blueprint $table) => $table->dropColumn('member_id'));
        Schema::table('gym_members', fn (Blueprint $table) => $table->dropColumn('loyalty_points'));
        Schema::dropIfExists('gym_loyalty_entries');
    }
};
