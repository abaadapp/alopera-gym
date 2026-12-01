<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Commissions (owner's decision, 2026-12-01): each employee has a rate for training and one for nutrition; a run
 * pays her that share of the packages sold to her and paid in its month, one row per package so none is paid twice,
 * beside a bonus the owner adds by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_employees', function (Blueprint $table) {
            $table->decimal('training_commission', 5, 2)->default(0);
            $table->decimal('nutrition_commission', 5, 2)->default(0);
        });

        Schema::table('gym_payroll_items', function (Blueprint $table) {
            $table->decimal('commission', 12, 3)->default(0);
            $table->decimal('bonuses', 12, 3)->default(0);
            $table->string('bonus_notes')->nullable();
        });

        Schema::create('gym_payroll_commissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payroll_item_id')->constrained('gym_payroll_items')->cascadeOnDelete();
            $table->foreignId('pt_subscription_id')->constrained('gym_pt_subscriptions')->restrictOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->string('service', 12);
            $table->string('description');
            $table->date('paid_on');
            $table->decimal('base', 12, 3);
            $table->decimal('rate', 5, 2);
            $table->decimal('amount', 12, 3);
            $table->timestamps();
            $table->unique(['tenant_id', 'pt_subscription_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_payroll_commissions');
        Schema::table('gym_payroll_items', function (Blueprint $table) {
            $table->dropColumn(['commission', 'bonuses', 'bonus_notes']);
        });
        Schema::table('gym_employees', function (Blueprint $table) {
            $table->dropColumn(['training_commission', 'nutrition_commission']);
        });
    }
};
