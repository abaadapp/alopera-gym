<?php

namespace App\Http\Middleware;

use App\Core\Auth\PermissionRegistry;
use App\Core\Auth\QuickLogin;
use App\Core\Backup\BackupHealth;
use App\Core\Branding\OfficialLogo;
use App\Core\Support\Images\SpacesOriginals;
use App\Core\Support\ImageStore;
use App\Core\Support\SiteLanguage;
use App\Core\Tenancy\BranchContext;
use App\Core\Tenancy\SiteDomains;
use App\Core\Tenancy\TenantContext;
use App\Http\Controllers\Club\NotificationController;
use App\Models\Branch;
use App\Models\StaffNotification;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Gym\Models\NutritionMeasurement;
use App\Modules\Gym\Models\NutritionPlan;
use App\Modules\Payroll\Models\Employee;
use App\Modules\Website\Http\Controllers\PortalController;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Middleware;
use Throwable;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * The address the browser shows: on the club's own domain the visitor's clean path (/plans), not the
     * /c/{club}/plans it is served by (ResolveCustomDomain keeps it in "site_uri").
     */
    public function urlResolver()
    {
        $uri = request()->attributes->get('site_uri');

        return is_string($uri) ? fn (): string => $uri : null;
    }

    /**
     * Everything is lazy: the tenant is resolved by route middleware that runs
     * after this one, so values are read when the page renders.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'appName' => config('app.name'),
            'logo' => OfficialLogo::url(app(TenantContext::class)->get()),
            // The year from the server: a device's clock can be wrong.
            'year' => now()->year,
            // Where the staff sign in (the panel's own host): the website's footer links to it.
            'staffLoginUrl' => fn () => app(SiteDomains::class)->adminRoot().'/login',
            // Read when the page is made: the draft preview switches to English inside its controller.
            'locale' => fn () => app()->getLocale(),
            'dir' => fn () => SiteLanguage::dir(app()->getLocale()),
            'auth' => fn () => $this->staff($request),
            'tenant' => fn () => $this->tenant(),
            'modules' => ['sales' => PermissionRegistry::moduleEnabled('sales'), 'inventory' => PermissionRegistry::moduleEnabled('inventory')],
            // Upload limits, so a form can say a file is too large before sending it; with optimized-only, how the
            // browser makes the light copy it sends instead of the original (ImageStore::browserPlan).
            'media' => ['max_image_kb' => (int) config('gym.max_image_kb'), 'max_request_kb' => (int) config('media.max_request_kb'), 'direct' => SpacesOriginals::enabled(), 'optimize' => ImageStore::browserPlan()],
            'member' => fn () => $this->member(),
            // The bell of the club panel's top bar: unread count and the latest few (App\Core\Notifications).
            'notifications' => fn () => $request->routeIs('club.*') && $request->user('web') instanceof User && app(TenantContext::class)->id() === $request->user('web')->tenant_id
                ? [
                    'unread' => StaffNotification::for($request->user('web'))->unread()->count(),
                    'items' => StaffNotification::for($request->user('web'))->latest('id')->limit(8)->get()->map(fn (StaffNotification $n) => NotificationController::row($n))->all(),
                ]
                : null,
            // Backups that cannot be relied on (incomplete, or none sound in 26 hours), for whoever manages them.
            'backupAlert' => fn () => $this->backupAlert($request),
            'flash' => fn () => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                // Done, but with something left undone (#290: the visit saved, the next appointment refused).
                'warning' => $request->session()->get('warning'),
                'token' => $request->session()->get('device_token'),
                // The 360dialog webhook token just made: shown once, stored encrypted.
                'webhook_token' => $request->session()->get('webhook_token'),
                // A temporary password just issued for a staff account: shown once, never stored readable.
                'password' => $request->session()->get('password'),
                // Unique per response that carries a message, so the same text twice still shows twice.
                'id' => $request->session()->hasAny(['success', 'error', 'warning']) ? (string) Str::ulid() : null,
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    private function backupAlert(Request $request): ?array
    {
        $user = $request->user('web');
        $tenant = app(TenantContext::class)->get();
        if (! $request->routeIs('club.*') || ! $user instanceof User || ! $tenant || $tenant->id !== $user->tenant_id || ! $user->hasPermission('backups.manage')) {
            return null;
        }
        try {
            return app(BackupHealth::class)->alert($tenant);
        } catch (Throwable $e) {
            report($e); // the backup disk unreadable: never a broken page for it

            return null;
        }
    }

    /** @return array<string, mixed>|null */
    private function staff(Request $request): ?array
    {
        $user = $request->user('web');
        if (! $user instanceof User) {
            return null;
        }

        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role?->name,
                'role_key' => $user->role?->key,
                // Her own employee file (2026-12-09): «دوامي» shows for an account linked to one.
                'employee_id' => app(TenantContext::class)->check() ? Employee::where('user_id', $user->id)->value('id') : null,
            ],
            'permissions' => $user->permissions(),
            'branch' => $this->branch($user),
            // TEMPORARY (#282): for the owner, whether this browser shows the one-tap sign-in buttons; null for others.
            'quick_login' => QuickLogin::enabled() && $user->isOwner() ? QuickLogin::owner($request)?->id === $user->id : null,
        ];
    }

    /**
     * The top bar's branch: the one shown, whether the user is tied to it, and — for a club-wide user of a club with
     * more than one branch — the branches to choose from.
     *
     * @return array{current: array{id: int, name: string}|null, locked: bool, options: list<array{id: int, name: string}>, multi: bool}|null
     */
    private function branch(User $user): ?array
    {
        // Only inside the user's own club (a staff member may also be looking at another club's website).
        if (app(TenantContext::class)->id() === null || app(TenantContext::class)->id() !== $user->tenant_id) {
            return null;
        }
        $context = app(BranchContext::class);
        $current = $context->current($user);
        $options = $context->canSwitch($user) ? Branch::where('is_active', true)->orderByDesc('is_main')->orderBy('name')->get(['id', 'name']) : collect();

        return [
            'current' => $current ? ['id' => $current->id, 'name' => $current->name] : null,
            'locked' => ! $context->canSwitch($user),
            'options' => $options->count() > 1 ? $options->map(fn (Branch $b) => ['id' => $b->id, 'name' => $b->name])->all() : [],
            // The club has more than one open branch (screens between branches — transfers, supply — show only then).
            'multi' => $context->canSwitch($user) ? $options->count() > 1 : Branch::where('is_active', true)->count() > 1,
        ];
    }

    /** @return array<string, mixed>|null */
    private function tenant(): ?array
    {
        $tenant = app(TenantContext::class)->get();

        return $tenant ? self::tenantPayload($tenant) : null;
    }

    /** @return array<string, mixed> */
    public static function tenantPayload(Tenant $tenant): array
    {
        return [
            'id' => $tenant->id,
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            // The website's address: the club's own domain when the panel and the website are apart.
            'site_url' => route('site.home', ['club' => $tenant->slug]),
            'logo_url' => $tenant->logoUrl(),
            'primary_color' => $tenant->primary_color,
            'secondary_color' => $tenant->secondary_color,
            'currency' => $tenant->currency,
            'phone' => $tenant->phone,
            'takes_cash' => $tenant->takesCash(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function member(): ?array
    {
        if (! app(TenantContext::class)->check()) {
            return null;
        }

        $member = auth('member')->user();

        return $member ? ['id' => $member->id, 'name' => $member->full_name, 'member_no' => $member->member_no,
            // «تغذيتي» in her portal, once her nutritionist has written her a plan or a measurement (#290).
            'nutrition' => NutritionPlan::where('member_id', $member->id)->exists() || NutritionMeasurement::where('member_id', $member->id)->exists(),
            // «برنامجي التدريبي», once she has or had a training package.
            'training' => PortalController::hasTraining($member->id),
        ] : null;
    }
}
