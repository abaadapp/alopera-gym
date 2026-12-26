<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «الأجهزة» (2026-12-26): the machines that bring money without an API — the card terminal, the fridge, the coffee
 * machine — and what the bank paid in for each, read from the bank statement the owner uploads. The statement itself,
 * its balance and what went out of the account are never stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('revenue_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('kind', 10); // terminal: card payments the system already has | vending: revenue of its own
            $table->string('merchant_account', 30); // the number the bank writes first on this machine's deposits
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'merchant_account']);
        });
        DB::statement("ALTER TABLE revenue_devices ADD CONSTRAINT revenue_devices_kind_check CHECK (kind IN ('terminal', 'vending'))");

        Schema::create('revenue_device_deposits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('revenue_device_id')->nullable()->constrained()->restrictOnDelete(); // null: not known yet
            $table->string('merchant_account', 30)->nullable();
            $table->date('posted_on');
            $table->decimal('amount', 12, 3);
            $table->string('description', 255);
            $table->string('fingerprint', 64); // the same line in another statement is the same deposit
            $table->string('status', 10)->default('pending'); // pending | confirmed | disputed | ignored
            $table->string('note', 500)->nullable();
            $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'fingerprint']);
            $table->index(['tenant_id', 'posted_on']);
            $table->index(['revenue_device_id', 'posted_on']);
        });
        DB::statement("ALTER TABLE revenue_device_deposits ADD CONSTRAINT revenue_device_deposits_status_check CHECK (status IN ('pending', 'confirmed', 'disputed', 'ignored'))");
        DB::statement('ALTER TABLE revenue_device_deposits ADD CONSTRAINT revenue_device_deposits_amount_check CHECK (amount > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('revenue_device_deposits');
        Schema::dropIfExists('revenue_devices');
    }
};
