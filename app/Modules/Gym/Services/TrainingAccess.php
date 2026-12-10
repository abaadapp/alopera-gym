<?php

namespace App\Modules\Gym\Services;

use App\Models\User;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\PtSubscription;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may open and write a member's training file (ملف التدريب, 2026-12-10). With training.view_all (and the owner)
 * every member's; with training.files the trainer's own trainees: a member with a personal-training package (service
 * training) whose trainer is the trainer record linked to her account, whatever its status. An account not linked to
 * a trainer record has none. The callers answer a member outside this with 404, as the nutrition file does.
 */
final class TrainingAccess
{
    /** Whether this user opens and writes the member's training file. */
    public static function allows(User $user, int $memberId): bool
    {
        if ($user->can('training.view_all')) {
            return true;
        }
        if (! $user->can('training.files') || ! $user->trainer) {
            return false;
        }

        return self::subscriptions($user)->where('member_id', $memberId)->exists();
    }

    /**
     * The training packages this user sees: every one with training.view_all; else those whose trainer is her own
     * trainer record (none when the account is not linked to one).
     *
     * @return Builder<PtSubscription>
     */
    public static function subscriptions(User $user): Builder
    {
        return PtSubscription::query()
            ->whereHas('package', fn ($q) => $q->withTrashed()->where('service', 'training'))
            ->when(! $user->can('training.view_all'), fn ($q) => $q->where('trainer_id', $user->trainer?->id ?? 0));
    }

    /**
     * Whether she may log this private session (and close it, when still open): a training session of a member whose
     * file she opens, and — as PtController::close — her own session unless she schedules sessions or sees every file.
     * Her own session stays hers to log after its package ended (it was held while the package was current), not once
     * the package was cancelled.
     */
    public static function canLogSession(User $user, PtSession $session): bool
    {
        $subscription = PtSubscription::whereKey($session->pt_subscription_id)
            ->whereHas('package', fn ($q) => $q->withTrashed()->where('service', 'training'))->first(['id', 'status']);
        if (! $subscription) {
            return false;
        }

        $own = $user->trainer && $session->trainer_id === $user->trainer->id;
        if ($own && $user->can('training.files') && $subscription->status !== PtSubscription::CANCELLED) {
            return true;
        }

        return self::allows($user, $session->member_id) && ($user->can('pt.schedule') || $user->can('training.view_all'));
    }
}
