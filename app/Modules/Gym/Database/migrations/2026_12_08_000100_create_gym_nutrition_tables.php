<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The nutrition file (#290), one per member (not per package: a renewal keeps her history). Free health text is
 * stored encrypted (the models cast it), so these columns are text whatever their length.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gym_nutrition_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('gym_members')->cascadeOnDelete();
            $table->string('goal', 20);
            $table->text('goal_note')->nullable();
            $table->json('conditions')->nullable();
            $table->text('conditions_other')->nullable();
            $table->text('medications')->nullable();
            $table->text('supplements')->nullable();
            $table->text('allergies')->nullable();
            $table->text('avoided_foods')->nullable();
            $table->decimal('sleep_hours', 3, 1)->nullable();
            $table->decimal('water_liters', 3, 1)->nullable();
            $table->string('activity_level', 20)->nullable();
            $table->text('work_pattern')->nullable();
            $table->unsignedSmallInteger('meals_per_day')->nullable();
            $table->string('eating_out', 20)->nullable();
            $table->text('sugars')->nullable();
            $table->text('notes')->nullable();
            $table->decimal('height_cm', 4, 1)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'member_id']);
        });

        Schema::create('gym_nutrition_measurements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('gym_members')->cascadeOnDelete();
            $table->date('measured_on');
            $table->decimal('weight_kg', 5, 2)->nullable();
            $table->decimal('body_fat_pct', 4, 1)->nullable();
            $table->decimal('muscle_kg', 5, 2)->nullable();
            $table->decimal('water_pct', 4, 1)->nullable();
            $table->decimal('visceral_fat', 4, 1)->nullable();
            $table->decimal('waist_cm', 4, 1)->nullable();
            $table->decimal('hip_cm', 4, 1)->nullable();
            $table->decimal('arm_cm', 4, 1)->nullable();
            $table->decimal('thigh_cm', 4, 1)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'member_id', 'measured_on']);
        });

        Schema::create('gym_nutrition_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('gym_members')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->date('starts_on')->nullable();
            $table->unsignedSmallInteger('calories')->nullable();
            $table->unsignedSmallInteger('protein_g')->nullable();
            $table->unsignedSmallInteger('carbs_g')->nullable();
            $table->unsignedSmallInteger('fat_g')->nullable();
            $table->decimal('water_liters', 3, 1)->nullable();
            $table->json('meals');
            $table->text('instructions')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'member_id', 'version']);
        });

        Schema::create('gym_nutrition_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('gym_members')->cascadeOnDelete();
            $table->foreignId('pt_session_id')->unique()->constrained('gym_pt_sessions')->cascadeOnDelete();
            $table->foreignId('pt_subscription_id')->constrained('gym_pt_subscriptions')->cascadeOnDelete();
            $table->foreignId('measurement_id')->nullable()->constrained('gym_nutrition_measurements')->nullOnDelete();
            $table->foreignId('plan_id')->nullable()->constrained('gym_nutrition_plans')->nullOnDelete();
            $table->unsignedSmallInteger('adherence')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'member_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_nutrition_visits');
        Schema::dropIfExists('gym_nutrition_plans');
        Schema::dropIfExists('gym_nutrition_measurements');
        Schema::dropIfExists('gym_nutrition_profiles');
    }
};
