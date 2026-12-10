<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The training file (ملف التدريب, 2026-12-10), one per member, beside the nutrition file and built the same way: the
 * health questionnaire, the measurements and fitness tests, the training program in versions, and the session log.
 * Free health text is stored encrypted (the models cast it), so these columns are text whatever their length.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gym_training_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('gym_members')->cascadeOnDelete();
            $table->string('goal', 20);
            $table->text('goal_note')->nullable();
            $table->string('fitness_level', 20)->nullable();
            $table->text('experience')->nullable();
            $table->text('injuries')->nullable();
            $table->text('surgeries')->nullable();
            $table->json('conditions')->nullable();
            $table->text('conditions_other')->nullable();
            $table->text('medications')->nullable();
            $table->boolean('doctor_clearance')->nullable();
            $table->text('clearance_note')->nullable();
            $table->unsignedSmallInteger('days_per_week')->nullable();
            $table->text('preferred_times')->nullable();
            $table->text('limitations')->nullable();
            $table->text('notes')->nullable();
            $table->decimal('height_cm', 4, 1)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'member_id']);
        });

        Schema::create('gym_training_measurements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('gym_members')->cascadeOnDelete();
            $table->date('measured_on');
            $table->decimal('weight_kg', 5, 2)->nullable();
            $table->decimal('body_fat_pct', 4, 1)->nullable();
            $table->decimal('muscle_kg', 5, 2)->nullable();
            $table->decimal('chest_cm', 4, 1)->nullable();
            $table->decimal('waist_cm', 4, 1)->nullable();
            $table->decimal('hip_cm', 4, 1)->nullable();
            $table->decimal('arm_cm', 4, 1)->nullable();
            $table->decimal('thigh_cm', 4, 1)->nullable();
            $table->unsignedSmallInteger('resting_hr')->nullable();
            $table->unsignedSmallInteger('pushups')->nullable();
            $table->unsignedSmallInteger('plank_seconds')->nullable();
            $table->unsignedSmallInteger('squats')->nullable();
            $table->unsignedSmallInteger('cardio_minutes')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'member_id', 'measured_on']);
        });

        Schema::create('gym_training_programs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('gym_members')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('title', 120)->nullable();
            $table->string('goal', 20)->nullable();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->json('days');
            $table->text('instructions')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'member_id', 'version']);
        });

        Schema::create('gym_training_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('gym_members')->cascadeOnDelete();
            $table->foreignId('pt_session_id')->nullable()->unique()->constrained('gym_pt_sessions')->cascadeOnDelete();
            $table->date('logged_on');
            $table->foreignId('program_id')->nullable()->constrained('gym_training_programs')->nullOnDelete();
            $table->json('exercises')->nullable();
            $table->unsignedSmallInteger('effort')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'member_id', 'logged_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_training_logs');
        Schema::dropIfExists('gym_training_programs');
        Schema::dropIfExists('gym_training_measurements');
        Schema::dropIfExists('gym_training_profiles');
    }
};
