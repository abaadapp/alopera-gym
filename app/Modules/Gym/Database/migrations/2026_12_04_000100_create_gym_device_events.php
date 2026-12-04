<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ZKTeco PUSH devices (docs/DEVICES.md). Such a device names itself by its serial number alone, before any club is
 * known, so a serial belongs to one PUSH device across the whole system. And what happens on the line — a device
 * connecting again, a serial nobody listed, a changed address, an upload not accepted yet — is kept per club for the
 * devices page, a few weeks long.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("CREATE UNIQUE INDEX gym_access_devices_push_serial ON gym_access_devices (UPPER(serial_number)) WHERE driver = 'zkteco_push' AND serial_number IS NOT NULL");

        Schema::create('gym_device_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('access_device_id')->nullable()->constrained('gym_access_devices')->cascadeOnDelete();
            $table->string('kind', 40); // DeviceEvent::KINDS
            $table->string('level', 10)->default('info'); // info|warning|error
            $table->string('serial_number', 40)->nullable(); // the serial a device gave, also when no device is listed for it
            $table->string('ip', 45)->nullable();
            $table->json('context')->nullable(); // small facts only: never a body, a template or a photo
            $table->timestamp('occurred_at')->index();
            $table->timestamps();
            $table->index(['tenant_id', 'kind', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_device_events');
        DB::statement('DROP INDEX IF EXISTS gym_access_devices_push_serial');
    }
};
