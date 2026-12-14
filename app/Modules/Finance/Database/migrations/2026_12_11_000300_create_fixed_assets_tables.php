<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The fixed assets register (2026-12-11): the club's equipment and furniture with their cost, supplier, warranty and
 * maintenance schedule; the maintenance log; and the alerts sent (one per asset, date and threshold, so the daily job
 * never sends one twice). No depreciation and no journal entry: the asset was paid where it was bought.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixed_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('number', 20);
            $table->string('name', 160);
            $table->string('category', 80)->nullable();
            $table->string('location', 120)->nullable();
            $table->string('serial_number', 120)->nullable();
            $table->date('purchase_date')->nullable();
            $table->decimal('cost', 12, 3)->default(0);
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->string('supplier_name', 160)->nullable();
            $table->date('warranty_until')->nullable();
            $table->unsignedSmallInteger('maintenance_interval_months')->nullable();
            $table->date('next_maintenance_on')->nullable();
            $table->string('status', 20)->default('in_service'); // in_service | under_maintenance | retired
            $table->date('retired_on')->nullable();
            $table->string('retired_reason', 255)->nullable();
            $table->text('notes')->nullable();
            $table->string('file_path')->nullable();
            $table->string('file_name', 200)->nullable();
            $table->string('file_mime', 120)->nullable();
            $table->unsignedInteger('file_size')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'next_maintenance_on']);
            $table->index(['tenant_id', 'warranty_until']);
        });
        DB::statement("ALTER TABLE fixed_assets ADD CONSTRAINT fixed_assets_status_check CHECK (status IN ('in_service', 'under_maintenance', 'retired'))");
        DB::statement('ALTER TABLE fixed_assets ADD CONSTRAINT fixed_assets_cost_check CHECK (cost >= 0)');
        DB::statement("ALTER TABLE fixed_assets ADD CONSTRAINT fixed_assets_retired_check CHECK (status <> 'retired' OR (retired_on IS NOT NULL AND retired_reason IS NOT NULL))");

        Schema::create('fixed_asset_maintenances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fixed_asset_id')->constrained('fixed_assets')->cascadeOnDelete();
            $table->date('done_on');
            $table->string('description', 500);
            $table->decimal('cost', 12, 3)->nullable();
            $table->string('performed_by', 160)->nullable(); // the technician or company, as written
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['fixed_asset_id', 'done_on']);
            $table->index(['tenant_id', 'done_on']);
        });
        DB::statement('ALTER TABLE fixed_asset_maintenances ADD CONSTRAINT fixed_asset_maintenances_cost_check CHECK (cost IS NULL OR cost >= 0)');

        Schema::create('fixed_asset_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fixed_asset_id')->constrained('fixed_assets')->cascadeOnDelete();
            $table->string('kind', 20); // warranty | maintenance
            $table->date('due_on');     // the warranty's end or the maintenance date the alert was about
            $table->smallInteger('threshold'); // warranty 30, 7; maintenance 7, 0 (today), -1 (overdue)
            $table->smallInteger('days_left');
            $table->timestamps();
            $table->unique(['fixed_asset_id', 'kind', 'due_on', 'threshold'], 'fixed_asset_alerts_once');
            $table->index(['tenant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixed_asset_alerts');
        Schema::dropIfExists('fixed_asset_maintenances');
        Schema::dropIfExists('fixed_assets');
    }
};
