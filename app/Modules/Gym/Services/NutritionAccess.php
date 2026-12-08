<?php

namespace App\Modules\Gym\Services;

use App\Models\User;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\PtSubscription;

/**
 * Who may read or write a member's nutrition file (#290). No permission of its own: with nutrition.view_all (and the
 * owner) every member with a nutrition package; the nutritionist (nutrition.view) through her own packages with that
 * member — writing while one is current (active or awaiting payment), reading once they have ended (completed or
 * expired), nothing when she has only cancelled ones or none. The callers answer null with 404.
 */
final class NutritionAccess
{
    public const WRITE = 'write';

    public const READ = 'read';

    /** @return self::WRITE|self::READ|null */
    public static function level(User $user, int $memberId): ?string
    {
        $all = $user->can('nutrition.view_all');
        if (! $all && ! $user->trainer) {
            return null;
        }

        $statuses = PtSubscription::where('member_id', $memberId)
            ->whereHas('package', fn ($q) => $q->withTrashed()->where('service', 'nutrition'))
            ->when(! $all, fn ($q) => $q->where('trainer_id', $user->trainer->id))
            ->pluck('status');

        if ($all) {
            return $statuses->isEmpty() ? null : self::WRITE;
        }
        if ($statuses->intersect([PtSubscription::ACTIVE, PtSubscription::PENDING])->isNotEmpty()) {
            return self::WRITE;
        }

        return $statuses->intersect([PtSubscription::COMPLETED, PtSubscription::EXPIRED])->isNotEmpty() ? self::READ : null;
    }

    /**
     * Whether she may record the visit of this follow-up and close it: a nutrition session of a member whose file she
     * writes, and — as PtController::close — her own session unless she schedules sessions or sees every file. Her own
     * follow-up still open stays hers to record after its package ended (expired overnight after a session on its last
     * day): the session was held while the package was current. Not once the package was cancelled.
     */
    public static function canRunSession(User $user, PtSession $session): bool
    {
        $subscription = PtSubscription::whereKey($session->pt_subscription_id)
            ->whereHas('package', fn ($q) => $q->where('service', 'nutrition'))->first(['id', 'status']);
        if (! $subscription) {
            return false;
        }

        $own = $user->trainer && $session->trainer_id === $user->trainer->id;
        if ($own && $session->status === PtSession::SCHEDULED && $subscription->status !== PtSubscription::CANCELLED) {
            return true;
        }

        return self::level($user, $session->member_id) === self::WRITE
            && ($user->can('pt.schedule') || $user->can('nutrition.view_all') || $own);
    }
}
