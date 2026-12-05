<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Commands the system sends a ZKTeco PUSH device (docs/DEVICES.md, phase 2): put a member on it, open its screen to
 * take the face, open it to take a finger. The device fetches one with getrequest and reports on it with devicecmd;
 * one is out at a time. Only the kinds DeviceCommand::KINDS knows are ever written: never a delete.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gym_device_commands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('access_device_id')->constrained('gym_access_devices')->cascadeOnDelete();
            $table->foreignId('member_id')->nullable()->constrained('gym_members')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 30); // DeviceCommand::KINDS
            $table->string('pin', 20); // the user number on the device
            $table->string('status', 15)->default('queued'); // queued|sent|done|failed|expired|cancelled
            $table->integer('return_code')->nullable(); // the device's Return (0 is done)
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['access_device_id', 'status', 'id']);
            $table->index(['tenant_id', 'member_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_device_commands');
    }
};
