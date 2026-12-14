<?php

use App\Http\Middleware\PrivateLinkPage;
use App\Modules\Gym\Http\Controllers\PublicTeamNoteController;
use App\Modules\Inventory\Http\Controllers\ShopController;
use App\Modules\Website\Http\Controllers\GiftSiteController;
use App\Modules\Website\Http\Controllers\PayController;
use App\Modules\Website\Http\Controllers\PortalAuthController;
use App\Modules\Website\Http\Controllers\PortalController;
use App\Modules\Website\Http\Controllers\SiteController;
use Illuminate\Support\Facades\Route;

// Public website
Route::get('/', [SiteController::class, 'home'])->name('site.home');
Route::get('/plans', [SiteController::class, 'plans'])->name('site.plans');
Route::get('/programs', [SiteController::class, 'programs'])->name('site.programs');
Route::get('/trainers', [SiteController::class, 'trainers'])->name('site.trainers');
Route::get('/schedule', [SiteController::class, 'schedule'])->name('site.schedule');
Route::get('/news', [SiteController::class, 'news'])->name('site.news');
Route::get('/news/{slug}', [SiteController::class, 'showPost'])->name('site.post');
Route::get('/contact', [SiteController::class, 'contact'])->name('site.contact');
Route::post('/contact', [SiteController::class, 'sendContact'])->middleware('throttle:public-forms')->name('site.contact.send');
Route::get('/privacy', [SiteController::class, 'privacy'])->name('site.privacy');
Route::get('/terms', [SiteController::class, 'terms'])->name('site.terms');
Route::get('/sitemap.xml', [SiteController::class, 'sitemap'])->name('site.sitemap');

// «ملاحظات الفريق» open to anyone with the link (owner's decisions, 2026-12-12 and 2026-12-13): view, add, edit a text and
// change a status, never delete; not indexed, not in the sitemap; per address, adding 10 a minute and 100 a day, changing
// 30 a minute and 300 a day, the feed 120 a minute (PublicTeamNoteController).
Route::prefix('note')->name('site.team-notes.')->middleware(PrivateLinkPage::class)->group(function () {
    Route::get('/', [PublicTeamNoteController::class, 'index'])->middleware('throttle:notes-public-feed')->name('index');
    Route::get('/feed', [PublicTeamNoteController::class, 'feed'])->middleware('throttle:notes-public-feed')->name('feed');
    Route::post('/', [PublicTeamNoteController::class, 'store'])->middleware('throttle:notes-public')->name('store');
    Route::patch('/{note}', [PublicTeamNoteController::class, 'update'])->whereNumber('note')->middleware('throttle:notes-public-edit')->name('update');
});

// Shop: the products the club shows on its website; orders land in the panel (sales module).
Route::get('/shop', [ShopController::class, 'index'])->name('site.shop');
Route::get('/shop/cart', [ShopController::class, 'cart'])->name('site.shop.cart');
Route::get('/shop/{product}', [ShopController::class, 'show'])->whereNumber('product')->name('site.shop.product');
Route::post('/shop/orders', [ShopController::class, 'store'])->middleware('throttle:public-forms')->name('site.shop.order.store');
Route::get('/shop/orders/{token}', [ShopController::class, 'order'])->where('token', '[A-Za-z0-9]{40}')->name('site.shop.order');
Route::post('/shop/orders/{token}/pay', [ShopController::class, 'pay'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:public-forms')->name('site.shop.order.pay');

// Sign-up with plan choice
Route::get('/join', [PortalAuthController::class, 'register'])->name('site.join');
Route::post('/join', [PortalAuthController::class, 'storeRegistration'])->middleware('throttle:public-forms')->name('site.join.store');

// Online payment: pay link (WhatsApp/portal) and gateway return page. The return page never activates anything.
Route::get('/pay/return/{reference}', [PayController::class, 'return'])->name('site.pay.return');
Route::get('/pay/status/{reference}', [PayController::class, 'status'])->name('site.pay.status');
// A payment link's own address (v2): opens a page only while it is its invoice's live link.
Route::get('/pay/link/{token}', [PayController::class, 'link'])->where('token', '[A-Za-z0-9]{48}')->name('site.pay.link');
Route::post('/pay/link/{token}', [PayController::class, 'startLink'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:public-forms')->name('site.pay.link.start');
// A payment link reception sent for a membership (MembershipCheckouts): nothing is sold until it is paid.
Route::get('/pay/checkout/{token}', [PayController::class, 'checkout'])->where('token', '[A-Za-z0-9]{48}')->name('site.checkout.show');
// Her health answers on that page, before paying (owner's decision, 2026-12-10); then on to Paymob.
Route::post('/pay/checkout/{token}/health', [PayController::class, 'saveHealth'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:public-forms')->name('site.checkout.health');
Route::post('/pay/checkout/{token}', [PayController::class, 'startCheckout'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:public-forms')->name('site.checkout.start');
// A discount code on the WhatsApp assistant's payment page (owner's decision, 2026-12-05).
Route::post('/pay/checkout/{token}/coupon', [PayController::class, 'applyCoupon'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:public-forms')->name('site.checkout.coupon');
Route::get('/pay/{token}', [PayController::class, 'show'])->where('token', '[A-Za-z0-9]{48}')->name('site.pay.show');
Route::post('/pay/{token}', [PayController::class, 'start'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:public-forms')->name('site.pay.start');
Route::get('/invoice/{token}', [PayController::class, 'invoice'])->where('token', '[A-Za-z0-9]{48}')->name('site.invoice');
// The same invoice paper as the club panel prints: its print page and its PDF, by the same unguessable link.
Route::get('/invoice/{token}/print', [PayController::class, 'invoicePrint'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:portal')->name('site.invoice.print');
Route::get('/invoice/{token}/pdf', [PayController::class, 'invoicePdf'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:portal')->name('site.invoice.pdf');

// Gift memberships (#192): buy a published plan as a gift, its card at a secret link, and claiming it.
Route::get('/gift/plan/{plan}', [GiftSiteController::class, 'create'])->whereNumber('plan')->name('site.gift.create');
Route::post('/gift/plan/{plan}', [GiftSiteController::class, 'store'])->whereNumber('plan')->middleware('throttle:public-forms')->name('site.gift.store');
// The same for a published training or nutrition package (package gifts, 2026-12-02).
Route::get('/gift/package/{package}', [GiftSiteController::class, 'createPackage'])->whereNumber('package')->name('site.gift.package.create');
Route::post('/gift/package/{package}', [GiftSiteController::class, 'storePackage'])->whereNumber('package')->middleware('throttle:public-forms')->name('site.gift.package.store');
Route::get('/gift/{token}', [GiftSiteController::class, 'show'])->where('token', '[A-Za-z0-9]{48}')->middleware(['throttle:portal', PrivateLinkPage::class])->name('site.gift.show');
// The recipient's WhatsApp number, confirmed by her message from it before the gift is paid (the buyer's own page).
Route::get('/gift/{token}/verify', [GiftSiteController::class, 'verify'])->where('token', '[A-Za-z0-9]{48}')->middleware(['throttle:portal', PrivateLinkPage::class])->name('site.gift.verify');
Route::post('/gift/{token}/verify/code', [GiftSiteController::class, 'newCode'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:public-forms')->name('site.gift.code');
Route::post('/gift/{token}/verify/phone', [GiftSiteController::class, 'changePhone'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:public-forms')->name('site.gift.phone');
Route::post('/gift/{token}/pay', [GiftSiteController::class, 'pay'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:public-forms')->name('site.gift.pay');
Route::get('/gift/{token}/claim', [GiftSiteController::class, 'claim'])->where('token', '[A-Za-z0-9]{48}')->middleware(['throttle:portal', PrivateLinkPage::class])->name('site.gift.claim');
Route::post('/gift/{token}/register', [GiftSiteController::class, 'register'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:public-forms')->name('site.gift.register');

// Member portal
Route::prefix('portal')->name('portal.')->group(function () {
    Route::middleware('guest:member')->group(function () {
        Route::get('/login', [PortalAuthController::class, 'login'])->name('login');
        Route::post('/login', [PortalAuthController::class, 'authenticate'])->middleware('throttle:login')->name('login.store');
    });

    // auth.session: a member's session signed in with a password that has since changed ends on its next request.
    Route::middleware(['auth:member', 'auth.session', 'member.active', 'throttle:portal'])->group(function () {
        Route::post('/logout', [PortalAuthController::class, 'logout'])->name('logout');
        Route::get('/', [PortalController::class, 'dashboard'])->name('dashboard');
        Route::get('/renew', [PortalController::class, 'renew'])->name('renew');
        Route::post('/renew', [PortalController::class, 'storeRenewal'])->name('renew.store');
        Route::get('/invoices', [PortalController::class, 'invoices'])->name('invoices');
        Route::post('/invoices/{invoice}/pay', [PortalController::class, 'pay'])->name('invoices.pay');
        Route::post('/checkout/pay', [PortalController::class, 'payCheckout'])->name('checkout.pay');
        Route::get('/classes', [PortalController::class, 'classes'])->name('classes');
        Route::get('/nutrition', [PortalController::class, 'nutrition'])->name('nutrition');
        Route::get('/training', [PortalController::class, 'training'])->name('training');
        Route::post('/classes/{session}/book', [PortalController::class, 'book'])->name('classes.book');
        Route::post('/bookings/{booking}/cancel', [PortalController::class, 'cancelBooking'])->name('bookings.cancel');
        Route::get('/profile', [PortalController::class, 'profile'])->name('profile');
        Route::put('/profile', [PortalController::class, 'updateProfile'])->name('profile.update');
        Route::get('/gift/{token}', [GiftSiteController::class, 'redeemForm'])->where('token', '[A-Za-z0-9]{48}')->middleware(PrivateLinkPage::class)->name('gift.redeem');
        Route::post('/gift/{token}', [GiftSiteController::class, 'redeem'])->where('token', '[A-Za-z0-9]{48}')->name('gift.redeem.store');
    });
});
