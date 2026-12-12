<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\QuickLoginController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\StaffAppManifestController;
use App\Http\Middleware\TeamNotesGuest;
use App\Modules\Messaging\Http\Controllers\WhatsAppWebhookController;
use App\Modules\Payments\Http\Controllers\PaymobWebhookController;
use Illuminate\Support\Facades\Route;

/*
| Route map
|   /                 the gym's website (config gym.home_club), else the staff sign-in
|   /login            staff sign-in
|   /app/*            the gym's panel: the owner, staff by permission, and the point of sale
|   /note             the team's notes board («ملاحظات الفريق»), with the panel's guards; open to anyone on the club's domain
|   /c/{club}/*       club website and member portal — tenant = slug
|   /webhooks/*       Paymob and WhatsApp callbacks (signature-verified)
|   /api/devices/v1/* access-control hardware (routes/api.php)
*/

Route::get('/', HomeController::class)->name('landing');

// The staff app's manifest (the panel saved to a phone's home screen). Public, as a browser fetches it without the
// session; under /app so the club's domain sends it to the panel's address like the rest of the panel.
Route::get('/app/manifest.webmanifest', StaffAppManifestController::class)->name('staff.manifest');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:login')->name('login.store');
    // TEMPORARY (#282): one-tap sign-in, only in a browser the owner unlocked (App\Core\Auth\QuickLogin).
    Route::post('/login/quick/{user}', [QuickLoginController::class, 'login'])->whereNumber('user')->middleware('throttle:login')->name('login.quick');
    Route::post('/login/quick/role/{role}', [QuickLoginController::class, 'loginAsRole'])->whereNumber('role')->middleware('throttle:login')->name('login.quick.role');
    Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'email'])->middleware('throttle:public-forms')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'reset'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])->middleware('throttle:public-forms')->name('password.update');
});

Route::post('/logout', [LoginController::class, 'destroy'])->middleware('auth')->name('logout');

// auth.session: a session signed in with a password that has since changed is ended on its next request (other devices
// after a change, every device after a reset or a manager's change); the device that made the change keeps its own.
Route::prefix('app')->name('club.')->middleware(['auth', 'auth.session', 'tenant.user', 'branch.guard'])->group(function () {
    require app_path('Http/club-routes.php');
    require app_path('Modules/Gym/Http/routes.php');
    require app_path('Modules/Finance/Http/routes.php');
    require app_path('Modules/Payments/Http/routes.php');
    require app_path('Modules/Accounting/Http/routes.php');
    require app_path('Modules/Payroll/Http/routes.php');
    require app_path('Modules/Documents/Http/routes.php');
    require app_path('Modules/Integrations/Http/routes.php');
    // Sales (products, point of sale, website orders) and, separately, suppliers and purchases — each behind its
    // own switch (GYM_SALES_MODULE, GYM_INVENTORY_MODULE); a switched-off module answers 404, its data is kept.
    Route::middleware('module:sales')->group(app_path('Modules/Inventory/Http/routes.php'));
    Route::middleware('module:inventory')->group(app_path('Modules/Inventory/Http/purchasing-routes.php'));
    require app_path('Modules/Messaging/Http/routes.php');
    require app_path('Modules/Website/Http/cms-routes.php');
    require app_path('Modules/Reports/Http/routes.php');
});

// «ملاحظات الفريق» (2026-12-12): the panel's guards at a short address of its own, /note (outside /app: the address the
// owner sends the team). On the club's domain /note is the same board open to anyone, view and add (site-routes.php);
// a guest opening the panel's /note is sent there, or to the sign-in from the managers' link (TeamNotesGuest).
Route::prefix('note')->name('club.team-notes.')->middleware([TeamNotesGuest::class, 'auth', 'auth.session', 'tenant.user', 'branch.guard'])
    ->group(app_path('Modules/Gym/Http/notes-routes.php'));

Route::prefix('c/{club}')->middleware('site.tenant')
    ->where(['club' => '[a-z0-9-]+'])
    ->group(app_path('Modules/Website/Http/site-routes.php'));

Route::prefix('webhooks')->name('webhooks.')->middleware('throttle:webhooks')->group(function () {
    Route::post('/paymob', PaymobWebhookController::class)->name('paymob');
    Route::get('/whatsapp', [WhatsAppWebhookController::class, 'verify'])->name('whatsapp.verify');
    Route::post('/whatsapp', [WhatsAppWebhookController::class, 'receive'])->name('whatsapp');
    Route::post('/whatsapp/360dialog', [WhatsAppWebhookController::class, 'receive360'])->name('whatsapp.d360');
});
