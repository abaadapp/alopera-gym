<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Training and nutrition packages as the website lists them (owner's request, 2026-12-02):
 *  - validity is optional: validity_days null (and no validity_months) means the package does not expire. Existing
 *    values are kept as they are.
 *  - validity_months: a length in months (a nutrition follow-up of 1, 2, 3 months); when set it decides the end date.
 *  - features / features_en: what the package includes, a list; sort: its place on the website.
 *  - whatsapp_group: the subscriber joins the club's WhatsApp group with the nutritionists for the subscription.
 *  - sessions_count may be 0 (a package without follow-up sessions): the column is unsigned already.
 *
 * @deploy-destructive-reviewed 2026-12-05: the one change() makes validity_days nullable with no default — it loosens
 * the column (same smallint type, no rewrite), keeps every existing value and deletes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_pt_packages', function (Blueprint $table) {
            $table->unsignedSmallInteger('validity_days')->nullable()->default(null)->change();
            $table->unsignedSmallInteger('validity_months')->nullable();
            $table->json('features')->nullable();
            $table->json('features_en')->nullable();
            $table->integer('sort')->default(0);
            $table->boolean('whatsapp_group')->default(false);
        });
    }

    public function down(): void
    {
        // A package with no expiry gets the old default back, so the column can be required again.
        DB::table('gym_pt_packages')->whereNull('validity_days')->update(['validity_days' => 60]);
        Schema::table('gym_pt_packages', function (Blueprint $table) {
            $table->dropColumn(['validity_months', 'features', 'features_en', 'sort', 'whatsapp_group']);
            $table->unsignedSmallInteger('validity_days')->nullable(false)->default(60)->change();
        });
    }
};
