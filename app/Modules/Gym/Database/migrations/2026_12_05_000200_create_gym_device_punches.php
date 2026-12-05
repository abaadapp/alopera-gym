<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The entry records a ZKTeco PUSH terminal sends (ATTLOG, docs/DEVICES.md): who on the device (its own number, the
 * PIN), when, and how it was read. Kept once each — the device sends a record again when it is not sure it arrived —
 * and with what the system made of it: the member's check-in, the staff member's punch, or why neither.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gym_device_punches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('access_device_id')->constrained('gym_access_devices')->cascadeOnDelete();
            $table->string('pin', 32); // the person's number on the device
            $table->timestamp('punched_at'); // the device's time, read in the club's timezone
            $table->unsignedSmallInteger('status')->nullable(); // the device's punch state (0 in, 1 out, …)
            $table->unsignedSmallInteger('verify')->nullable(); // how it was read (1 fingerprint, 15 face, …)
            $table->string('outcome', 20); // DevicePunch::OUTCOMES
            $table->string('holder_type', 20)->nullable(); // member|user, when the number is linked
            $table->unsignedBigInteger('holder_id')->nullable();
            $table->foreignId('check_in_id')->nullable()->constrained('gym_check_ins')->nullOnDelete();
            $table->foreignId('staff_attendance_id')->nullable()->constrained('gym_staff_attendances')->nullOnDelete();
            $table->timestamps();
            $table->unique(['access_device_id', 'pin', 'punched_at']);
            $table->index(['tenant_id', 'access_device_id', 'punched_at']);
            $table->index(['tenant_id', 'outcome', 'pin']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_device_punches');
    }
};
