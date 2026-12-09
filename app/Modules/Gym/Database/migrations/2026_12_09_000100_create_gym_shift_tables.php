<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Staff shifts (2026-12-09): the shifts management defines, the weekly roster that repeats, the days generated from it
 * (each holding the times planned that day, so the past never changes when a shift or the roster does), the days or
 * shifts closed, and the staff's requests. New tables only: punches (gym_staff_attendances) stay as they are and the
 * statuses are read from them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gym_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 60);
            $table->string('kind', 10)->default('work'); // work|break
            $table->time('starts_at');
            $table->time('ends_at');
            $table->string('color', 20)->nullable();
            $table->smallInteger('sort')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'archived_at']);
        });
        DB::statement('ALTER TABLE gym_shifts ADD CONSTRAINT gym_shifts_ends_after_start CHECK (ends_at > starts_at)');

        Schema::create('gym_shift_patterns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shift_id')->constrained('gym_shifts')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('gym_employees')->cascadeOnDelete();
            $table->smallInteger('weekday'); // Carbon dayOfWeek: 0 Sunday … 6 Saturday
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'shift_id', 'weekday']);
            $table->index(['tenant_id', 'employee_id']);
        });
        DB::statement('ALTER TABLE gym_shift_patterns ADD CONSTRAINT gym_shift_patterns_weekday CHECK (weekday BETWEEN 0 AND 6)');

        Schema::create('gym_shift_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->date('date');
            // No delete rule: a shift with days is archived, never deleted (the club's own deletion still cascades).
            $table->foreignId('shift_id')->constrained('gym_shifts');
            $table->foreignId('employee_id')->constrained('gym_employees')->cascadeOnDelete();
            $table->time('starts_at');
            $table->time('ends_at');
            $table->string('status', 10)->default('work'); // work|leave|cancelled
            $table->string('source', 10)->default('pattern'); // pattern|manual|swap|request
            $table->string('note')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'date', 'shift_id', 'employee_id']);
            $table->index(['tenant_id', 'employee_id', 'date']);
        });

        Schema::create('gym_shift_closures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->foreignId('shift_id')->nullable()->constrained('gym_shifts')->cascadeOnDelete(); // null: the whole club
            $table->string('reason');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        DB::statement('CREATE UNIQUE INDEX gym_shift_closures_one_per_shift ON gym_shift_closures (tenant_id, date, shift_id) WHERE shift_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX gym_shift_closures_one_per_day ON gym_shift_closures (tenant_id, date) WHERE shift_id IS NULL');

        Schema::create('gym_shift_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('type', 12); // swap|cover|emergency|correction
            $table->string('status', 20); // awaiting_colleague|pending|approved|rejected|declined|withdrawn
            $table->foreignId('employee_id')->constrained('gym_employees')->cascadeOnDelete();
            $table->foreignId('shift_day_id')->nullable()->constrained('gym_shift_days')->nullOnDelete();
            $table->foreignId('colleague_id')->nullable()->constrained('gym_employees')->cascadeOnDelete();
            $table->foreignId('colleague_day_id')->nullable()->constrained('gym_shift_days')->nullOnDelete();
            $table->timestamp('colleague_answered_at')->nullable();
            $table->json('change')->nullable();
            $table->string('reason');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'employee_id']);
            $table->index(['tenant_id', 'colleague_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_shift_requests');
        Schema::dropIfExists('gym_shift_closures');
        Schema::dropIfExists('gym_shift_days');
        Schema::dropIfExists('gym_shift_patterns');
        Schema::dropIfExists('gym_shifts');
    }
};
