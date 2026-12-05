<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Package gifts (client change request, 2026-12-02): a gift is a membership plan (as before), a personal-training
 * package or a nutrition package (PtPackage, service training|nutrition). The same table, model and service: `kind`
 * says which, `pt_package_id` is the package bought (the plan stays null), `plan_snapshot` keeps the package's terms
 * at purchase, and redemption fills `pt_subscription_id` (unique: one subscription per gift, one gift per
 * subscription) as `membership_id` is for a plan. Every gift before this is a membership. A package may be offered
 * as a gift or not (`giftable`, on by default, as plans).
 *
 * @deploy-destructive-reviewed 2026-12-05: the one change() makes membership_plan_id nullable — it loosens the column
 * and deletes nothing. The check constraint holds for every gift sold before (all are memberships, and the plan column
 * was required), and the new unique key is on a new column that is empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_gift_memberships', function (Blueprint $table) {
            $table->string('kind', 12)->default('membership'); // membership|training|nutrition
            $table->foreignId('pt_package_id')->nullable()->constrained('gym_pt_packages')->restrictOnDelete();
            $table->foreignId('pt_subscription_id')->nullable()->unique()->constrained('gym_pt_subscriptions')->restrictOnDelete();
            $table->foreignId('membership_plan_id')->nullable()->change();
        });
        // A membership gift names its plan, a package gift its package: never neither.
        DB::statement("alter table gym_gift_memberships add constraint gym_gift_memberships_item_check check (
            (kind = 'membership' and membership_plan_id is not null) or (kind in ('training', 'nutrition') and pt_package_id is not null))");

        Schema::table('gym_pt_packages', function (Blueprint $table) {
            $table->boolean('giftable')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('gym_pt_packages', fn (Blueprint $table) => $table->dropColumn('giftable'));
        DB::statement('alter table gym_gift_memberships drop constraint if exists gym_gift_memberships_item_check');
        Schema::table('gym_gift_memberships', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pt_subscription_id');
            $table->dropConstrainedForeignId('pt_package_id');
            $table->dropColumn('kind');
        });
        // Back to a plan on every gift: only possible while no package gift was sold (those rows would have none).
        Schema::table('gym_gift_memberships', fn (Blueprint $table) => $table->foreignId('membership_plan_id')->nullable(false)->change());
    }
};
