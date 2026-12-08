<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Attendance and the door device by employee file (owner's decision, 2026-12-08): a staff member with no sign-in account
 * has attendance too. Attendance rows and device commands gain the employee file beside the account; every row an
 * account with a file made so far is given that file. An attendance row may now have no account (user_id null).
 *
 * Going back: a row with no account cannot stay under a not-null user_id, so down() deletes those rows — attendance
 * recorded for staff without an account after this migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_staff_attendances', function (Blueprint $table) {
            $table->foreignId('employee_id')->nullable()->after('user_id')->constrained('gym_employees')->nullOnDelete();
            $table->index(['tenant_id', 'employee_id', 'clock_in_at']);
        });
        Schema::table('gym_staff_attendances', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
        });
        Schema::table('gym_device_commands', function (Blueprint $table) {
            $table->foreignId('employee_id')->nullable()->after('user_id')->constrained('gym_employees')->nullOnDelete();
            $table->index(['tenant_id', 'employee_id']);
        });

        $this->backfill();
    }

    /** Every attendance row and device command of an account with an employee file is given that file. */
    public function backfill(): void
    {
        foreach (['gym_staff_attendances', 'gym_device_commands'] as $table) {
            DB::statement("update {$table} set employee_id = e.id from gym_employees e
                where {$table}.employee_id is null and {$table}.user_id is not null
                  and e.user_id = {$table}.user_id and e.tenant_id = {$table}.tenant_id");
        }
    }

    public function down(): void
    {
        DB::table('gym_staff_attendances')->whereNull('user_id')->delete();
        Schema::table('gym_staff_attendances', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
        });
        Schema::table('gym_staff_attendances', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'employee_id', 'clock_in_at']);
            $table->dropConstrainedForeignId('employee_id');
        });
        Schema::table('gym_device_commands', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'employee_id']);
            $table->dropConstrainedForeignId('employee_id');
        });
    }
};
