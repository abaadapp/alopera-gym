<?php

namespace App\Modules\Gym\Services;

use App\Core\Tenancy\TenantContext;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use Illuminate\Support\Facades\DB;

/**
 * Fair shares (owner's decision, 2026-12-14): a training or nutrition package sold with no coach chosen — on WhatsApp,
 * the website, the point of sale, a gift, or at the desk left on «توزيع تلقائي» — goes to the coach of its kind who has
 * the fewest packages in hand (waiting for payment or active). A tie goes to the one who was given one least recently,
 * then to the oldest record, so the shares turn round evenly.
 *
 * Nutrition is counted package by package (owner's decision, 2026-12-15): the nutritionists share each nutrition
 * package equally — the fewest in hand of this package, then the one given this package least recently, then any
 * package. Training keeps counting every training package together.
 *
 * Training goes to trainers, nutrition to nutritionists; only active ones, and among them those who sign in (a coach
 * with no account would get clients she cannot see) unless none does. A coach chosen by staff, a gift's coach and a
 * package's own default coach are kept as they are. Picks in one club wait on each other, so two sales at the same
 * moment never land on the same coach by both reading the old counts.
 */
final class FairAssignment
{
    /** Where the pick lock sits among PostgreSQL's advisory locks: (PICK_LOCKS, tenant id). */
    private const PICK_LOCKS = 7401;

    /** The coach this package goes to, or null when the club has none of its kind. Run inside the sale's transaction. */
    public static function pick(PtPackage $package): ?Trainer
    {
        $role = $package->service === 'nutrition' ? 'nutritionist' : 'trainer';
        DB::select('select pg_advisory_xact_lock(?, ?)', [self::PICK_LOCKS, (int) app(TenantContext::class)->id()]);

        $coaches = Trainer::query()->where('is_active', true)->where('role', $role);
        if ((clone $coaches)->whereNotNull('user_id')->exists()) {
            $coaches->whereNotNull('user_id');
        }

        $given = fn () => PtSubscription::query()->whereColumn('gym_pt_subscriptions.trainer_id', 'gym_trainers.id');
        // Nutrition is shared out package by package (owner's decision, 2026-12-15): the counts are of this package.
        $samePackage = fn ($q) => $q->when($package->serviceKind() === 'nutrition', fn ($q) => $q->where('pt_package_id', $package->id));
        $inHand = $samePackage($given()->selectRaw('count(*)')->whereIn('status', [PtSubscription::PENDING, PtSubscription::ACTIVE]));
        $lastGiven = $samePackage($given()->selectRaw('max(created_at)'));

        return $coaches->select('gym_trainers.*')
            ->selectSub($inHand, 'in_hand')
            ->selectSub($lastGiven, 'last_given')
            // A package new to both: the one given any package least recently.
            ->selectSub($given()->selectRaw('max(created_at)'), 'last_any')
            ->orderBy('in_hand')
            ->orderByRaw('last_given asc nulls first')
            ->orderByRaw('last_any asc nulls first')
            ->orderBy('gym_trainers.id')
            ->first();
    }
}
