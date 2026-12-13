<?php

namespace App\Providers;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\PermissionRegistry;
use App\Core\Notifications\StaffNotifier;
use App\Core\Support\Phone;
use App\Core\Support\SiteLanguage;
use App\Core\Tenancy\BranchContext;
use App\Core\Tenancy\IdPresenceVerifier;
use App\Core\Tenancy\SiteDomains;
use App\Core\Tenancy\TenantContext;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Documents\Models\BusinessDocument;
use App\Modules\Finance\Models\CreditNote;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Gym\Models\Booking;
use App\Modules\Gym\Models\ClassSession;
use App\Modules\Gym\Models\GiftMembership;
use App\Modules\Gym\Models\Member;
use App\Modules\Gym\Models\Membership;
use App\Modules\Gym\Models\MembershipPlan;
use App\Modules\Gym\Models\Program;
use App\Modules\Gym\Models\PtPackage;
use App\Modules\Gym\Models\PtSession;
use App\Modules\Gym\Models\PtSubscription;
use App\Modules\Inventory\Models\GoodsReceipt;
use App\Modules\Inventory\Models\PosDevice;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductAddon;
use App\Modules\Inventory\Models\PurchaseOrder;
use App\Modules\Inventory\Models\Sale;
use App\Modules\Inventory\Models\Stocktake;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Inventory\Models\Supplier;
use App\Modules\Inventory\Models\SupplierBill;
use App\Modules\Inventory\Models\SupplierPayment;
use App\Modules\Inventory\Models\SupplyRequest;
use App\Modules\Reports\Services\ReportCatalog;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator as ValidatorInstance;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SiteDomains::class);
        // Reset for every request and every queued job.
        $this->app->scoped(TenantContext::class);
        $this->app->scoped(BranchContext::class);
        $this->app->scoped(StaffNotifier::class);
        // `exists` on an id: a value that is not a number is invalid, not a database error (IdPresenceVerifier).
        $this->app->extend('validation.presence', fn ($verifier, $app) => new IdPresenceVerifier($app['db']));
        $this->app->scoped(AuditLogger::class);
    }

    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        // migrate:fresh / migrate:refresh / migrate:reset / db:wipe refuse to run in production.
        DB::prohibitDestructiveCommands($this->app->isProduction());

        $this->registerSiteAddresses();

        // A staff password-reset link is on the panel's own address (APP_URL), never on the Host of the request that
        // asked for it: a request sent with a Host of someone's choosing would otherwise put the reset token in a genuine
        // e-mail pointing at their server.
        ResetPassword::createUrlUsing(fn ($user, string $token) => rtrim((string) config('app.url'), '/')
            .route('password.reset', ['token' => $token, 'email' => $user->getEmailForPasswordReset()], false));

        // `composer dev`: the worker listens on both queues (WhatsApp goes through "notifications")
        // and the scheduler runs memberships, reminders and class generation, as in production.
        DevCommands::artisan('queue:listen --queue=notifications,default --tries=3 --timeout=0', 'queue');
        DevCommands::artisan('schedule:work', 'scheduler');

        // Short, stable aliases in *_type columns — no PHP class names in the database.
        Relation::enforceMorphMap([
            'tenant' => Tenant::class,
            'user' => User::class,
            'member' => Member::class,
            'membership' => Membership::class,
            'gift_membership' => GiftMembership::class,
            'pt_subscription' => PtSubscription::class,
            // The invoice catalogue's services (a draft's lines, a program sold): billed from them, nothing activated.
            'membership_plan' => MembershipPlan::class,
            'pt_package' => PtPackage::class,
            'program' => Program::class,
            'pt_session' => PtSession::class,
            'booking' => Booking::class,
            'class_session' => ClassSession::class,
            'invoice' => Invoice::class,
            'payment' => Payment::class,
            'credit_note' => CreditNote::class,
            'product' => Product::class,
            'product_addon' => ProductAddon::class,
            'sale' => Sale::class,
            'purchase_order' => PurchaseOrder::class,
            'goods_receipt' => GoodsReceipt::class,
            'supplier_bill' => SupplierBill::class,
            'supplier_payment' => SupplierPayment::class,
            'supplier' => Supplier::class,
            'stocktake' => Stocktake::class,
            'stock_transfer' => StockTransfer::class,
            'supply_request' => SupplyRequest::class,
            'pos_device' => PosDevice::class,
            'business_document' => BusinessDocument::class,
        ]);

        // Staff passwords (owner's decision, 2026-12-10): 8 characters and nothing more, even a simple one — the owner
        // gives her staff easy ones. Installing the gym (gym:install) keeps its own strict rule for the owner's account.
        Password::defaults(fn () => Password::min(8));

        $this->registerGates();
        $this->registerRateLimiters();
        $this->registerDateWords();

        Event::listen(Login::class, function (Login $event): void {
            if ($event->user instanceof User) {
                $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
                app(AuditLogger::class)->log('auth.login', $event->user, tenantId: $event->user->tenant_id);
            }
        });
    }

    /**
     * «قبل اليوم», «بعد الآن» in the date rules' messages, not «today», «now»: Laravel looks a compared value up only per
     * field (validation.values.<field>.today), so the words of validation.values (today, now, tomorrow, yesterday) are
     * put in here for every field. A field compared with another still shows that field's name; a real date as written.
     */
    private function registerDateWords(): void
    {
        foreach (['after', 'after_or_equal', 'before', 'before_or_equal', 'date_equals'] as $dateRule) {
            Validator::replacer($dateRule, function (string $message, string $attribute, string $rule, array $parameters, ValidatorInstance $validator): string {
                $date = (string) ($parameters[0] ?? '');
                if (! strtotime($date)) {
                    return str_replace(':date', $validator->getDisplayableAttribute($date), $message);
                }
                $shown = $validator->getDisplayableValue($attribute, $date);
                $key = 'validation.values.'.strtolower($date);
                if ($shown === $date && preg_match('/^[a-z]+$/i', $date) && is_string($word = trans($key)) && $word !== $key) {
                    $shown = $word;
                }

                return str_replace(':date', $shown, $message);
            });
        }
    }

    /**
     * Links name their own address wherever they are made (a page on either address, an e-mail, a WhatsApp message
     * sent by a queued job): the website and portal on the club's domain with clean paths (/plans), everything else
     * on APP_URL. Without the split (a development copy, the tests) links stay as they were.
     */
    private function registerSiteAddresses(): void
    {
        Tenant::saved(fn () => $this->app->make(SiteDomains::class)->flush());

        URL::formatHostUsing(function (string $root, $route) {
            $domains = $this->app->make(SiteDomains::class);
            if ($route === null || ! $domains->enabled()) {
                return $root;
            }

            return SiteDomains::isSiteRoute($route) ? $domains->siteRoot() : $domains->adminRoot();
        });

        URL::formatPathUsing(function (string $path, $route) {
            if (! SiteDomains::isSiteRoute($route)) {
                return $path;
            }
            $domains = $this->app->make(SiteDomains::class);
            if ($domains->enabled()) {
                $path = $domains->cleanPath($path) ?? $path;
            }

            // A page served in English or Urdu links to pages in its language (/en/plans, /ur/plans): SiteLocale.
            return SiteLanguage::path($path, SiteLanguage::current());
        });
    }

    private function registerGates(): void
    {
        // Club permissions come from the user's role; nothing else can grant them.
        Gate::before(function ($user, string $ability) {
            if (! $user instanceof User) {
                return null;
            }

            if (PermissionRegistry::exists($ability)) {
                return $user->hasPermission($ability);
            }

            return null;
        });

        // The reports page: for whoever may open at least one report (each report checks its own permissions).
        Gate::define('reports.any', fn (User $user) => app(ReportCatalog::class)->any($user));
        // The sales list: for whoever follows sales or handles website orders (the latter sees the orders only).
        Gate::define('sales.records', fn (User $user) => $user->canAny(['sales.view', 'orders.manage']));
        // Viewing what a manage permission edits: the view permission, or the manage one (which always shows it too).
        Gate::define('plans.records', fn (User $user) => $user->canAny(['plans.view', 'plans.manage']));
        Gate::define('pt.records', fn (User $user) => $user->canAny(['pt.view', 'pt.sessions', 'pt.manage']));
        // Scheduling and closing personal-training sessions: whoever manages them, or schedules them (reception).
        Gate::define('pt.schedule', fn (User $user) => $user->canAny(['pt.sessions', 'pt.manage']));
        // The nutrition subscribers page: her own assigned ones (nutrition.view) or every one (nutrition.view_all).
        Gate::define('nutrition.access', fn (User $user) => $user->canAny(['nutrition.view', 'nutrition.view_all']));
        // The training files: her own trainees' (training.files) or every member's (training.view_all).
        Gate::define('training.access', fn (User $user) => $user->canAny(['training.files', 'training.view_all']));
        // Closing a private session («تمت/غاب»): whoever marks attendance, and the nutritionist her own follow-ups (#263).
        Gate::define('pt.close', fn (User $user) => $user->canAny(['attendance.mark', 'nutrition.view']));
        // Deciding staff requests (2026-12-09): the shifts' manager, or whoever corrects punches (corrections only —
        // ShiftRequestService::mayDecide checks each request's type).
        Gate::define('shifts.decide', fn (User $user) => $user->canAny(['staff_shifts.manage', 'staff_attendance.manage']));
        // The requests page: whoever sees the roster, or corrects punches (who then sees the punch corrections only).
        Gate::define('shifts.requests', fn (User $user) => $user->canAny(['staff_shifts.view', 'staff_attendance.manage']));
        // Membership approval requests (2026-12-10): decided by the operation's permission (MembershipRequestService
        // checks each type); listed for whoever decides or sells (a seller sees her own).
        Gate::define('memberships.decide', fn (User $user) => $user->canAny(['memberships.upgrade', 'memberships.start_date']));
        Gate::define('memberships.requests', fn (User $user) => $user->canAny(['memberships.upgrade', 'memberships.start_date', 'memberships.sell']));
        // The WhatsApp section: whoever sees a chat (theirs or every one); its settings: whoever holds them or the
        // integrations. Each conversation is checked again on its own (ConversationAccess).
        // The website's contact messages: whoever handles them (the desk), or whoever manages the website.
        Gate::define('website.inbox', fn (User $user) => $user->canAny(['website.messages', 'website.manage']));
        Gate::define('whatsapp.access', fn (User $user) => $user->canAny(['whatsapp.view_all', 'whatsapp.view_assigned']));
        Gate::define('whatsapp.settings', fn (User $user) => $user->canAny(['whatsapp.manage_settings', 'integrations.manage']));
        // A provider's keys: WhatsApp's with whatsapp.settings, the others with the integrations.
        Gate::define('integrations.provider', fn (User $user, string $provider) => $provider === 'whatsapp' ? $user->can('whatsapp.settings') : $user->can('integrations.manage'));
    }

    private function registerRateLimiters(): void
    {
        // The account is the staff form's email or the portal form's login (an email or a phone). Each limit names
        // it: one IP at a time, any IP (guesses spread over many addresses), and one IP whatever the account.
        RateLimiter::for('login', function (Request $request) {
            $login = strtolower(trim((string) ($request->input('email') ?? $request->input('login'))));
            $account = $login === '' || str_contains($login, '@') ? $login : Phone::normalize($login);

            return [
                Limit::perMinute(5)->by($account.'|'.$request->ip()),
                Limit::perMinute(10)->by('account|'.$account),
                Limit::perMinute(20)->by($request->ip()),
            ];
        });

        RateLimiter::for('public-forms', fn (Request $request) => Limit::perMinute(6)->by($request->ip()));

        RateLimiter::for('portal', fn (Request $request) => Limit::perMinute(60)->by(
            optional($request->user('member'))->getAuthIdentifier() ?: $request->ip()
        ));

        RateLimiter::for('webhooks', fn (Request $request) => Limit::perMinute(300)->by($request->ip()));

        RateLimiter::for('devices', fn (Request $request) => Limit::perMinute(
            (int) config('gym.devices_rate_limit', 120)
        )->by(substr(hash('sha256', (string) $request->bearerToken()), 0, 16) ?: $request->ip()));

        RateLimiter::for('zk-push', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));

        // «ملاحظات الفريق»: adding a problem, 30 a minute a person (a stuck key or a script cannot flood the board).
        RateLimiter::for('notes', fn (Request $request) => Limit::perMinute(30)->by('notes|'.optional($request->user())->id));
        // The same board open without a sign-in at the website's /note (owner's decision, 2026-12-12): per address, adding
        // 10 a minute and 100 a day; the page and its 5-second poll 120 a minute (a few tabs behind one address).
        RateLimiter::for('notes-public', fn (Request $request) => [
            Limit::perMinute(10)->by('notes-public-m|'.$request->ip()),
            Limit::perDay(100)->by('notes-public-d|'.$request->ip()),
        ]);
        // Changing a text or a status there (owner's decision, 2026-12-13), counted apart from adding: 30 a minute, 300 a day.
        RateLimiter::for('notes-public-edit', fn (Request $request) => [
            Limit::perMinute(30)->by('notes-public-edit-m|'.$request->ip()),
            Limit::perDay(300)->by('notes-public-edit-d|'.$request->ip()),
        ]);
        RateLimiter::for('notes-public-feed', fn (Request $request) => Limit::perMinute(120)->by('notes-public-feed|'.$request->ip()));
        RateLimiter::for('exports', fn (Request $request) => Limit::perMinute(10)->by((string) optional($request->user())->id));

        // Named, so each has its own counter: a plain throttle:N,M counts every such route of a user together, and a
        // busy morning of receipts and transfers would lock the user out of pairing a till.
        // Drawing a paper (and above all a PDF) costs more than a page; a person printing is far below this.
        RateLimiter::for('papers', fn (Request $request) => Limit::perMinute(120)->by('papers|'.(optional($request->user())->id ?? $request->ip())));
        RateLimiter::for('stock', fn (Request $request) => Limit::perMinute(60)->by('stock|'.optional($request->user())->id));
        RateLimiter::for('pos-pairing', fn (Request $request) => [
            Limit::perMinute(10)->by('pair|'.optional($request->user())->id),
            Limit::perMinute(30)->by('pair-ip|'.$request->ip()),
        ]);
    }
}
