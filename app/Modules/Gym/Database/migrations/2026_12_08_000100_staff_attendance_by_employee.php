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
 * recorded for staff without an account after this migration. And the code before this change reads every device
 * number that is not an account's as a member's: down() gives each file's number to its account, and deletes the
 * numbers of files with no account (their punches keep no holder). Rolling back only the code (scripts/rollback-code.sh)
 * without down() leaves those numbers read as members' — run this down() first.
 *
 * @deploy-destructive-reviewed 2026-12-08: up() only adds two nullable columns, back-fills them (rewrites rows, keeping
 * every value) and loosens gym_staff_attendances.user_id to nullable (change(): same type, no rewrite, the foreign key
 * stays). Nothing is dropped or deleted going up; the deletions above are down()'s, on purpose.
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

    /**
     * Before the code that knows employee files is gone: each file's device number goes to its account, the numbers of
     * files with no account are deleted, and their punches keep no holder — so nothing is read as a member's.
     */
    public function withdrawEmployeeHolders(): void
    {
        foreach (['gym_access_credentials', 'gym_device_punches'] as $table) {
            DB::statement("update {$table} set holder_type = 'user', holder_id = e.user_id from gym_employees e
                where {$table}.holder_type = 'employee' and e.id = {$table}.holder_id and e.tenant_id = {$table}.tenant_id
                  and e.user_id is not null");
        }
        DB::table('gym_access_credentials')->where('holder_type', 'employee')->delete();
        DB::table('gym_device_punches')->where('holder_type', 'employee')->update(['holder_type' => null, 'holder_id' => null]);
    }

    public function down(): void
    {
        $this->withdrawEmployeeHolders();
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
