<?php

namespace App\Modules\Payroll\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\SystemRoles;
use App\Core\Support\Phone;
use App\Models\AuditLog;
use App\Models\User;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Gym\Models\Trainer;
use App\Modules\Payroll\Models\Employee;

/**
 * An employee's sign-in account opens her department's panel by itself: given the trainer or the nutritionist role
 * from the staff file, she is linked to her trainer record (the one on her file, else her own record already in the
 * team, else one made for her), so «لوحة المدربة» shows her classes and clients and «التغذية» her subscribers. Nobody
 * has to link her again from «المدربات».
 *
 * Her own record already in the team (2026-12-15: the nutritionists' subscribers were on the records the owner made in
 * «المدربات», while their accounts got a new empty one): the one record of her kind that no account and no other
 * staff file holds, with her phone, else her name. When her account is linked to a record kept off the website that is
 * empty or was made for her account by this link, and that record of hers holds clients, the link moves to it, what
 * the made one was given since moves with it, and the made one is turned off.
 *
 * A new record stays off the website until the owner shows it (a name on the site is the owner's choice). Reception
 * and every other role need nothing: their panels follow the role alone. Another role later leaves the record as it
 * is (her history and commission stay hers).
 */
final class StaffPanelLink
{
    /** role key => Trainer::ROLES */
    private const SERVICE = [SystemRoles::TRAINER => 'trainer', SystemRoles::NUTRITIONIST => 'nutritionist'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function sync(Employee $employee): void
    {
        $user = $employee->user_id ? User::find($employee->user_id) : null;
        if ($user) {
            $this->link($user, $employee);
        }
    }

    /**
     * An account saved without its staff file (from «المستخدمون», or a sign-in moved in by a command): through her file
     * when she has one, else on the account alone (her name and phone). With $create false (the one-time repair of the
     * accounts already there) an account with no record of hers keeps none: nothing is added to the team.
     */
    public function syncAccount(User $user, bool $create = true): void
    {
        $this->link($user, Employee::where('user_id', $user->id)->first(), $create);
    }

    private function link(User $user, ?Employee $employee, bool $create = true): void
    {
        $service = self::SERVICE[$user->loadMissing('role')->role?->key ?? ''] ?? null;
        if (! $service) {
            return;
        }

        $claimed = Employee::whereNotNull('trainer_id')->when($employee, fn ($q) => $q->whereKeyNot($employee->id))->pluck('trainer_id');
        $trainer = ($employee?->trainer_id ? Trainer::withTrashed()->find($employee->trainer_id) : null)
            ?? Trainer::where('user_id', $user->id)->whereNotIn('id', $claimed)->first();
        $own = $this->ownRecord($service, $employee?->phone ?: $user->phone, $employee?->name ?: $user->name, $claimed->all(), $trainer?->id);

        $created = false;
        $replaced = null;
        if (! $trainer && ! $own && ! $create) {
            return;
        }
        if (! $trainer) {
            $trainer = $own ?? (new Trainer)->forceFill(['name' => $employee?->name ?? $user->name, 'phone' => $employee?->phone ?? $user->phone, 'email' => $employee?->email ?? $user->email, 'branch_id' => $employee?->branch_id ?? $user->branch_id, 'is_public' => false]);
            $created = ! $own;
        } elseif ($own && ! $trainer->is_public && ! self::empty($own) && (self::empty($trainer) || self::madeForAccount($trainer))) {
            // The record made for her account gives way to her own one, which holds her clients; what was given to the
            // made one since (a package shared out to her) follows her there, and the made one leaves the pickers.
            $moved = self::moveWork($trainer, $own);
            $trainer->forceFill(['user_id' => null, 'is_active' => false])->save();
            $replaced = $trainer->id;
            $trainer = $own;
        }
        if ($trainer->trashed()) {
            $trainer->restore();
        }

        // One record per account: an older link of this account to another record is let go.
        Trainer::where('user_id', $user->id)->whereKeyNot($trainer->id ?? 0)->update(['user_id' => null]);
        $trainer->forceFill(['user_id' => $user->id, 'role' => $service, 'is_active' => true])->save();
        if ($employee && (int) $employee->trainer_id !== $trainer->id) {
            $employee->forceFill(['trainer_id' => $trainer->id])->save();
        }

        if ($created || $replaced || $trainer->wasChanged()) {
            $this->audit->log('employee.panel_linked', $employee ?? $user, ['trainer' => $trainer->id, 'role' => $service, 'created' => $created] + ($replaced ? ['replaced' => $replaced, 'moved' => $moved ?? 0] : []));
        }
    }

    /**
     * Her record already in the team: of her kind, held by no account and by no other staff file; the one with her
     * phone, else the one with her name. Two alike are left alone (the owner links one from «المدربات»).
     *
     * @param  list<int>  $claimed
     */
    private function ownRecord(string $service, ?string $phone, ?string $name, array $claimed, ?int $except): ?Trainer
    {
        $free = Trainer::whereNull('user_id')->where('role', $service)->whereNotIn('id', $claimed)->when($except, fn ($q) => $q->whereKeyNot($except))->get();
        $phone = filled($phone) ? Phone::normalize($phone) : null;
        $name = self::plain($name);

        foreach ([
            fn (Trainer $t) => $phone !== null && filled($t->phone) && Phone::normalize($t->phone) === $phone,
            fn (Trainer $t) => $name !== '' && self::plain($t->name) === $name,
        ] as $same) {
            $found = $free->filter($same);
            if ($found->count() === 1) {
                return $found->first();
            }
            if ($found->count() > 1) {
                return null;
            }
        }

        return null;
    }

    /** Made by this link for an account (its audit row says so), not by the owner in «المدربات». */
    private static function madeForAccount(Trainer $trainer): bool
    {
        return AuditLog::where('event', 'employee.panel_linked')->where('properties->trainer', $trainer->id)->where('properties->created', true)->exists();
    }

    /** Her packages, follow-ups and classes on the made record move to her own one: one person, one record. */
    private static function moveWork(Trainer $from, Trainer $to): int
    {
        return PtSubscription::where('trainer_id', $from->id)->update(['trainer_id' => $to->id])
            + PtSession::where('trainer_id', $from->id)->update(['trainer_id' => $to->id])
            + ClassSession::where('trainer_id', $from->id)->update(['trainer_id' => $to->id]);
    }

    /** No package, follow-up or class on it: nothing would be lost by leaving it. */
    private static function empty(Trainer $trainer): bool
    {
        return ! PtSubscription::where('trainer_id', $trainer->id)->exists()
            && ! PtSession::where('trainer_id', $trainer->id)->exists()
            && ! ClassSession::where('trainer_id', $trainer->id)->exists();
    }

    private static function plain(?string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $name)));
    }
}
