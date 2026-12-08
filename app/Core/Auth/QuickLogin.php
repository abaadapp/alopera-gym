<?php

namespace App\Core\Auth;

use App\Core\Tenancy\HomeGym;
use App\Core\Tenancy\TenantContext;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie as CookieValue;

/**
 * TEMPORARY (owner's request, 2026-12-07, #282): one-tap sign-in buttons on the staff sign-in page, so the owner can open
 * each staff member's panel and compare them. To be removed when she says so.
 *
 * The buttons never show to a visitor. They show only in a browser the owner unlocked from her own account menu: a
 * cookie (encrypted and authenticated with APP_KEY, like every cookie here) naming her, her club, the day it ends (30
 * days) and a fingerprint of her password hash — so changing her password, losing the owner role or being deactivated
 * withdraws every unlocked browser at once. No password is ever in the page: a button posts a staff account's id, and
 * the server signs in as it only for an unlocked browser, recording who did it (auth.quick_login).
 *
 * Off for good with GYM_QUICK_LOGIN=false.
 */
final class QuickLogin
{
    public const COOKIE = 'quick_login';

    public const DAYS = 30;

    /** Preview accounts' addresses: a domain that receives no mail (#288). */
    public const PREVIEW_DOMAIN = 'quick-preview.internal';

    public static function enabled(): bool
    {
        return (bool) config('gym.quick_login', true);
    }

    /** The cookie that unlocks this browser for the owner. */
    public static function unlock(User $owner): CookieValue
    {
        $payload = json_encode([
            'o' => $owner->id,
            't' => $owner->tenant_id,
            'h' => self::fingerprint($owner),
            'e' => now()->addDays(self::DAYS)->timestamp,
        ]);

        return Cookie::make(self::COOKIE, (string) $payload, self::DAYS * 24 * 60, '/', null, null, true, false, 'lax');
    }

    public static function lock(): CookieValue
    {
        return Cookie::forget(self::COOKIE);
    }

    /** The owner who unlocked this browser, if the unlock still holds. */
    public static function owner(Request $request): ?User
    {
        if (! self::enabled()) {
            return null;
        }
        $data = json_decode((string) $request->cookie(self::COOKIE), true);
        if (! is_array($data) || ! isset($data['o'], $data['t'], $data['h'], $data['e']) || (int) $data['e'] < now()->timestamp) {
            return null;
        }
        $owner = User::with('role')->find((int) $data['o']);
        if (! $owner || ! $owner->is_active || ! $owner->isOwner() || $owner->tenant_id !== (int) $data['t']
            || ! HomeGym::allowsPanel($owner->tenant_id) || ! hash_equals(self::fingerprint($owner), (string) $data['h'])) {
            return null;
        }

        return $owner;
    }

    /**
     * The accounts the buttons sign in as: the club's active staff, the owner first, then by role and name.
     *
     * @return list<array{id: int, name: string, role: string|null}>
     */
    public static function accounts(User $owner): array
    {
        return User::with('role')->where('tenant_id', $owner->tenant_id)->where('is_active', true)->limit(60)->get()
            // Preview accounts have their own buttons, by role (rolesWithoutAccounts).
            ->reject(fn (User $u) => DemoAccounts::blocked($u->email) || str_ends_with($u->email, '@'.self::PREVIEW_DOMAIN))
            ->sortBy(fn (User $u) => [$u->id === $owner->id ? 0 : 1, (string) $u->role?->name, $u->name])
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role?->name])
            ->values()->all();
    }

    /**
     * The club's roles (the owner's aside) that no active account holds yet: a button each, «معاينة: <role>», signing in
     * as that role's preview account (made on first tap). So the owner sees every kind of staff screen before her staff
     * have accounts (#288).
     *
     * @return list<array{id: int, role: string}>
     */
    public static function rolesWithoutAccounts(User $owner): array
    {
        $tenant = Tenant::find($owner->tenant_id);
        if (! $tenant) {
            return [];
        }

        return app(TenantContext::class)->run($tenant, fn () => Role::query()
            ->where('key', '!=', SystemRoles::OWNER)
            ->whereDoesntHave('users', fn ($q) => $q->where('is_active', true)->where('email', 'not like', '%@'.self::PREVIEW_DOMAIN))
            ->orderBy('id')->get(['id', 'name'])
            ->map(fn (Role $r) => ['id' => $r->id, 'role' => $r->name])->values()->all());
    }

    /**
     * The preview account of one of the club's roles, made the first time: «معاينة — <role>», an address on a domain
     * that receives no mail and a random password nobody knows, so it is reached only through these buttons. Removed
     * with this feature.
     */
    public static function previewAccount(User $owner, int $roleId): ?User
    {
        $tenant = Tenant::find($owner->tenant_id);
        $role = $tenant ? app(TenantContext::class)->run($tenant, fn () => Role::find($roleId)) : null;
        if (! $role || $role->key === SystemRoles::OWNER) {
            return null;
        }
        $email = 'preview-'.$tenant->id.'-'.$role->id.'@'.self::PREVIEW_DOMAIN;
        $user = User::where('email', $email)->first() ?? new User(['email' => $email]);
        $user->forceFill([
            'name' => 'معاينة — '.$role->name,
            'tenant_id' => $tenant->id,
            'role_id' => $role->id,
            'is_active' => true,
        ]);
        if (! $user->exists) {
            $user->password = Str::random(48);
        }
        $user->save();

        return $user->fresh('role');
    }

    /** A staff account the unlocking owner may sign in as: of her club, active, not a reserved demo address. */
    public static function account(User $owner, int $id): ?User
    {
        $user = User::with('role')->find($id);

        return $user && $user->tenant_id === $owner->tenant_id && $user->is_active && ! DemoAccounts::blocked($user->email) ? $user : null;
    }

    private static function fingerprint(User $owner): string
    {
        return substr(hash_hmac('sha256', (string) $owner->getAuthPassword(), (string) config('app.key')), 0, 32);
    }
}
