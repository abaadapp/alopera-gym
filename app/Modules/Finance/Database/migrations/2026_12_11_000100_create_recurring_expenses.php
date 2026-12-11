<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «المصاريف الثابتة» (2026-12-11): the bills the club pays on a schedule (rent, electricity, water…), and one due per
 * bill per date. A due is paid by a normal expense (expense_id) or skipped with a reason; nothing is recorded by itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('expense_category_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 120);
            $table->string('payee', 160)->nullable();
            $table->decimal('expected_amount', 12, 3);
            // Electricity, water: the amount is read off each bill; the expected one is a guide.
            $table->boolean('amount_varies')->default(false);
            // 1–28, or 0 for the month's last day.
            $table->unsignedSmallInteger('day_of_month');
            $table->unsignedSmallInteger('interval_months')->default(1);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            // The first day dues are opened from: the day it was added (or resumed), never the months before.
            $table->date('dues_from');
            $table->string('payment_method', 20)->default('cash');
            $table->unsignedSmallInteger('remind_days_before')->default(3);
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('recurring_expense_dues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recurring_expense_id')->constrained()->cascadeOnDelete();
            $table->date('due_on');
            $table->decimal('expected_amount', 12, 3);
            $table->string('status', 10)->default('pending');
            // The expense that paid it (expenses are soft-deleted; deleting one opens its due again).
            $table->foreignId('expense_id')->nullable()->unique()->constrained('expenses');
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('skipped_reason', 255)->nullable();
            $table->timestamp('skipped_at')->nullable();
            $table->foreignId('skipped_by')->nullable()->constrained('users')->nullOnDelete();
            // Each alert once: the reminder before, on the day, and late.
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('due_alerted_at')->nullable();
            $table->timestamp('overdue_alerted_at')->nullable();
            $table->timestamps();
            $table->unique(['recurring_expense_id', 'due_on']);
            $table->index(['tenant_id', 'status', 'due_on']);
        });

        DB::statement('alter table recurring_expenses add constraint recurring_expenses_day check (day_of_month between 0 and 28)');
        DB::statement('alter table recurring_expenses add constraint recurring_expenses_interval check (interval_months in (1, 2, 3, 6, 12))');
        DB::statement('alter table recurring_expenses add constraint recurring_expenses_amount check (expected_amount > 0)');
        DB::statement('alter table recurring_expenses add constraint recurring_expenses_dates check (ends_on is null or ends_on >= starts_on)');
        DB::statement("alter table recurring_expense_dues add constraint recurring_expense_dues_status check (status in ('pending', 'paid', 'skipped'))");
        DB::statement("alter table recurring_expense_dues add constraint recurring_expense_dues_paid check ((status = 'paid') = (expense_id is not null))");
        DB::statement("alter table recurring_expense_dues add constraint recurring_expense_dues_skipped check (status <> 'skipped' or skipped_reason is not null)");
    }

    public function down(): void
    {
        Schema::dropIfExists('recurring_expense_dues');
        Schema::dropIfExists('recurring_expenses');
    }
};
