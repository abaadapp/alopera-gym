<?php

use App\Http\Controllers\Club\ImageTicketController;
use App\Modules\Gym\Http\Controllers\BookingController;
use App\Modules\Gym\Http\Controllers\CheckInController;
use App\Modules\Gym\Http\Controllers\CouponController;
use App\Modules\Gym\Http\Controllers\DeviceController;
use App\Modules\Gym\Http\Controllers\GiftController;
use App\Modules\Gym\Http\Controllers\LoyaltyController;
use App\Modules\Gym\Http\Controllers\MemberController;
use App\Modules\Gym\Http\Controllers\MemberCredentialController;
use App\Modules\Gym\Http\Controllers\MemberDeviceController;
use App\Modules\Gym\Http\Controllers\MemberDocumentController;
use App\Modules\Gym\Http\Controllers\MemberNoteController;
use App\Modules\Gym\Http\Controllers\MembershipController;
use App\Modules\Gym\Http\Controllers\MembershipRequestController;
use App\Modules\Gym\Http\Controllers\MyShiftsController;
use App\Modules\Gym\Http\Controllers\NutritionController;
use App\Modules\Gym\Http\Controllers\NutritionFileController;
use App\Modules\Gym\Http\Controllers\NutritionVisitController;
use App\Modules\Gym\Http\Controllers\PlanController;
use App\Modules\Gym\Http\Controllers\ProgramController;
use App\Modules\Gym\Http\Controllers\PtController;
use App\Modules\Gym\Http\Controllers\PtPackageController;
use App\Modules\Gym\Http\Controllers\ReceptionController;
use App\Modules\Gym\Http\Controllers\RosterController;
use App\Modules\Gym\Http\Controllers\ScheduleController;
use App\Modules\Gym\Http\Controllers\SessionController;
use App\Modules\Gym\Http\Controllers\ShiftController;
use App\Modules\Gym\Http\Controllers\ShiftRequestController;
use App\Modules\Gym\Http\Controllers\StaffAttendanceController;
use App\Modules\Gym\Http\Controllers\SubscriptionWizardController;
use App\Modules\Gym\Http\Controllers\TrainerController;
use App\Modules\Gym\Http\Controllers\TrainerPanelController;
use App\Modules\Gym\Http\Controllers\TrainingController;
use App\Modules\Gym\Http\Controllers\TrainingFileController;
use Illuminate\Support\Facades\Route;

// ─── Role home screens ─────────────────────────────────────────────────
Route::get('/reception', [ReceptionController::class, 'index'])->middleware('can:checkin.perform')->name('reception');
Route::get('/trainer', [TrainerPanelController::class, 'index'])->middleware('can:classes.view')->name('trainer');
Route::get('/trainer/sessions/{session}', [TrainerPanelController::class, 'session'])->middleware('can:classes.view')->name('trainer.session');
// «إنهاء الحصة»: the trainer ends her own class once it has started (the unmarked become absent).
Route::post('/trainer/sessions/{session}/complete', [TrainerPanelController::class, 'complete'])->middleware('can:attendance.mark')->name('trainer.complete');

// ─── Members ───────────────────────────────────────────────────────────
Route::get('/members/search', [MemberController::class, 'search'])->middleware('can:members.view')->name('members.search');
Route::get('/members/export', [MemberController::class, 'export'])->middleware(['can:members.export', 'throttle:exports'])->name('members.export');
Route::get('/members', [MemberController::class, 'index'])->middleware('can:members.view')->name('members.index');
Route::get('/members/create', [MemberController::class, 'create'])->middleware('can:members.manage')->name('members.create');
Route::post('/members', [MemberController::class, 'store'])->middleware('can:members.manage')->name('members.store');
Route::get('/members/{member}', [MemberController::class, 'show'])->middleware('can:members.view')->name('members.show');
// Her health answers, for «اشتراك جديد» once she is picked (to whom her file shows them).
Route::get('/members/{member}/health', [MemberController::class, 'health'])->middleware('can:members.view')->name('members.health');
// With originals in Spaces: a signed address for the browser to put one original (404 while they are kept locally).
Route::post('/members/uploads', ImageTicketController::class)->defaults('folder', 'members')->middleware('can:members.manage')->name('members.uploads');
Route::post('/trainers/uploads', ImageTicketController::class)->defaults('folder', 'trainers')->middleware('can:trainers.manage')->name('trainers.uploads');
Route::post('/programs/uploads', ImageTicketController::class)->defaults('folder', 'programs')->middleware('can:classes.manage')->name('programs.uploads');
// The photo as it was uploaded (the original, for download); the screens show the light display copy.
Route::get('/members/{member}/photo', [MemberController::class, 'photo'])->middleware('can:members.view')->name('members.photo');
Route::get('/members/{member}/edit', [MemberController::class, 'edit'])->middleware('can:members.manage')->name('members.edit');
Route::put('/members/{member}', [MemberController::class, 'update'])->middleware('can:members.manage')->name('members.update');
Route::delete('/members/{member}', [MemberController::class, 'destroy'])->middleware('can:members.delete')->name('members.destroy');
Route::post('/members/{member}/portal-password', [MemberController::class, 'portalPassword'])->middleware('can:members.manage')->name('members.portal-password');
Route::get('/members/{member}/device-enrollment', [MemberDeviceController::class, 'show'])->middleware('can:members.manage')->name('members.device-enrollment');
Route::post('/members/{member}/device-enrollment', [MemberDeviceController::class, 'store'])->middleware(['can:members.manage', 'throttle:20,1'])->name('members.device-enrollment.store');
Route::post('/members/{member}/device-access', [MemberDeviceController::class, 'access'])->middleware(['can:members.manage', 'throttle:20,1'])->name('members.device-access');
Route::post('/members/{member}/device-reenroll', [MemberDeviceController::class, 'reenroll'])->middleware(['can:members.manage', 'throttle:20,1'])->name('members.device-reenroll');
Route::post('/members/{member}/device-remove', [MemberDeviceController::class, 'remove'])->middleware(['can:members.manage', 'throttle:20,1'])->name('members.device-remove');
Route::post('/members/{member}/device-remove/cancel', [MemberDeviceController::class, 'cancelRemove'])->middleware(['can:members.manage', 'throttle:20,1'])->name('members.device-remove-cancel');
Route::post('/members/{member}/enroll', [MemberController::class, 'enroll'])->middleware('can:members.manage')->name('members.enroll');
Route::post('/members/{member}/rotate-qr', [MemberController::class, 'rotateQr'])->middleware('can:members.manage')->name('members.rotate-qr');

Route::post('/members/{member}/documents', [MemberDocumentController::class, 'store'])->middleware('can:members.documents')->name('members.documents.store');
Route::get('/documents/{document}', [MemberDocumentController::class, 'download'])->middleware('can:members.documents')->name('documents.download');
Route::delete('/documents/{document}', [MemberDocumentController::class, 'destroy'])->middleware('can:members.documents')->name('documents.destroy');
Route::post('/members/{member}/notes', [MemberNoteController::class, 'store'])->middleware('can:members.manage')->name('members.notes.store');
Route::delete('/notes/{note}', [MemberNoteController::class, 'destroy'])->middleware('can:members.manage')->name('notes.destroy');
Route::post('/members/{member}/credentials', [MemberCredentialController::class, 'store'])->middleware('can:members.manage')->name('members.credentials.store');
Route::delete('/credentials/{credential}', [MemberCredentialController::class, 'destroy'])->middleware('can:members.manage')->name('credentials.destroy');

// ─── Memberships ───────────────────────────────────────────────────────
Route::get('/memberships', [MembershipController::class, 'index'])->middleware('can:memberships.view')->name('memberships.index');
Route::get('/memberships/export', [MembershipController::class, 'export'])->middleware(['can:memberships.view', 'can:members.export', 'throttle:exports'])->name('memberships.export');
Route::get('/memberships/quote', [MembershipController::class, 'quote'])->middleware('can:memberships.sell')->name('memberships.quote');
Route::post('/members/{member}/memberships', [MembershipController::class, 'store'])->middleware('can:memberships.sell')->name('memberships.store');
Route::post('/memberships/{membership}/freeze', [MembershipController::class, 'freeze'])->middleware('can:memberships.freeze')->name('memberships.freeze');
Route::post('/memberships/{membership}/freeze/cancel', [MembershipController::class, 'cancelFreeze'])->middleware('can:memberships.freeze')->name('memberships.freeze.cancel');
Route::post('/memberships/{membership}/resume', [MembershipController::class, 'resume'])->middleware('can:memberships.freeze')->name('memberships.resume');
Route::post('/memberships/{membership}/cancel', [MembershipController::class, 'cancel'])->middleware('can:memberships.cancel')->name('memberships.cancel');
Route::post('/memberships/{membership}/upgrade', [MembershipController::class, 'upgrade'])->middleware('can:memberships.upgrade')->name('memberships.upgrade');
Route::post('/memberships/{membership}/start-date', [MembershipController::class, 'startDate'])->middleware('can:memberships.start_date')->name('memberships.start-date');
// Approval requests (2026-12-10): sent by whoever sells, decided by the operation's permission, collected at the desk.
Route::post('/memberships/{membership}/requests', [MembershipRequestController::class, 'store'])->whereNumber('membership')->middleware(['can:memberships.sell', 'throttle:30,1'])->name('membership-requests.store');
Route::get('/membership-requests', [MembershipRequestController::class, 'index'])->middleware('can:memberships.requests')->name('membership-requests.index');
Route::post('/membership-requests/{membershipRequest}/approve', [MembershipRequestController::class, 'approve'])->whereNumber('membershipRequest')->middleware('can:memberships.decide')->name('membership-requests.approve');
Route::post('/membership-requests/{membershipRequest}/reject', [MembershipRequestController::class, 'reject'])->whereNumber('membershipRequest')->middleware('can:memberships.decide')->name('membership-requests.reject');
Route::post('/membership-requests/{membershipRequest}/withdraw', [MembershipRequestController::class, 'withdraw'])->whereNumber('membershipRequest')->middleware('can:memberships.requests')->name('membership-requests.withdraw');
Route::post('/membership-requests/{membershipRequest}/collect', [MembershipRequestController::class, 'collect'])->whereNumber('membershipRequest')->middleware('can:memberships.sell')->name('membership-requests.collect');
Route::post('/membership-links/{checkout}/cancel', [MembershipController::class, 'cancelLink'])->middleware('can:memberships.sell')->name('memberships.link.cancel');
// «اشتراك جديد»: a subscriber (picked, or registered with the sale), a plan and the whole payment, in one guided step.
Route::get('/subscriptions/new', [SubscriptionWizardController::class, 'create'])->middleware('can:memberships.sell')->name('subscriptions.create');
Route::post('/subscriptions', [SubscriptionWizardController::class, 'store'])->middleware('can:memberships.sell')->name('subscriptions.store');

// The plans' list is read with plans.view too (reception, trainers); changing them stays plans.manage.
Route::get('/plans', [PlanController::class, 'index'])->middleware('can:plans.records')->name('plans.index');
Route::resource('plans', PlanController::class)->only(['store', 'update', 'destroy'])->middleware('can:plans.manage');
Route::resource('coupons', CouponController::class)->except(['show', 'create', 'edit'])->middleware('can:plans.manage');

// Gift memberships (#192): issue, collect, list, redeem for a member, cancel.
Route::get('/gifts', [GiftController::class, 'index'])->middleware('can:gifts.view')->name('gifts.index');
Route::post('/gifts', [GiftController::class, 'store'])->middleware('can:gifts.create')->name('gifts.store');
Route::get('/gifts/members', [GiftController::class, 'members'])->middleware('can:gifts.redeem')->name('gifts.members');
Route::get('/gifts/{gift}', [GiftController::class, 'show'])->whereNumber('gift')->middleware('can:gifts.view')->name('gifts.show');
Route::post('/gifts/{gift}/pay', [GiftController::class, 'pay'])->whereNumber('gift')->middleware(['can:gifts.create', 'can:payments.record'])->name('gifts.pay');
Route::post('/gifts/{gift}/redeem', [GiftController::class, 'redeem'])->whereNumber('gift')->middleware('can:gifts.redeem')->name('gifts.redeem');
// The recipient's WhatsApp (#192): a new confirmation code (whoever issues gifts), a corrected number and a new send
// attempt (whoever manages them).
Route::post('/gifts/{gift}/code', [GiftController::class, 'newCode'])->whereNumber('gift')->middleware('can:gifts.create')->name('gifts.code');
Route::post('/gifts/{gift}/recipient', [GiftController::class, 'changeRecipient'])->whereNumber('gift')->middleware('can:gifts.manage')->name('gifts.recipient');
Route::post('/gifts/{gift}/resend', [GiftController::class, 'resend'])->whereNumber('gift')->middleware('can:gifts.manage')->name('gifts.resend');
Route::post('/gifts/{gift}/link', [GiftController::class, 'rotateLink'])->whereNumber('gift')->middleware('can:gifts.manage')->name('gifts.link');
Route::post('/gifts/{gift}/cancel', [GiftController::class, 'cancel'])->whereNumber('gift')->middleware('can:gifts.manage')->name('gifts.cancel');

// ─── Training ──────────────────────────────────────────────────────────
Route::resource('programs', ProgramController::class)->except(['show', 'create', 'edit'])->middleware('can:classes.manage');
Route::resource('trainers', TrainerController::class)->except(['show', 'create', 'edit'])->middleware('can:trainers.manage');
Route::get('/trainers/{trainer}/photo', [TrainerController::class, 'photo'])->middleware('can:trainers.manage')->name('trainers.photo');
Route::get('/programs/{program}/image', [ProgramController::class, 'image'])->middleware('can:classes.manage')->name('programs.image');
Route::put('/trainers/{trainer}/availability', [TrainerController::class, 'availability'])->middleware('can:trainers.manage')->name('trainers.availability');

Route::get('/schedule', [ScheduleController::class, 'index'])->middleware('can:classes.view')->name('schedule.index');
Route::post('/schedule', [ScheduleController::class, 'store'])->middleware('can:classes.manage')->name('schedule.store');
Route::put('/schedule/{schedule}', [ScheduleController::class, 'update'])->middleware('can:classes.manage')->name('schedule.update');
Route::delete('/schedule/{schedule}', [ScheduleController::class, 'destroy'])->middleware('can:classes.manage')->name('schedule.destroy');

Route::get('/sessions', [SessionController::class, 'index'])->middleware('can:classes.view')->name('sessions.index');
Route::post('/sessions', [SessionController::class, 'store'])->middleware('can:classes.manage')->name('sessions.store');
Route::post('/sessions/generate', [SessionController::class, 'generate'])->middleware('can:classes.manage')->name('sessions.generate');
Route::get('/sessions/{session}', [SessionController::class, 'show'])->middleware('can:classes.view')->name('sessions.show');
Route::put('/sessions/{session}', [SessionController::class, 'update'])->middleware('can:classes.manage')->name('sessions.update');
Route::post('/sessions/{session}/cancel', [SessionController::class, 'cancel'])->middleware('can:classes.manage')->name('sessions.cancel');

Route::post('/sessions/{session}/bookings', [BookingController::class, 'store'])->middleware('can:bookings.manage')->name('bookings.store');
Route::post('/bookings/{booking}/cancel', [BookingController::class, 'cancel'])->middleware('can:bookings.manage')->name('bookings.cancel');
Route::post('/bookings/{booking}/attendance', [BookingController::class, 'attendance'])->middleware('can:attendance.mark')->name('bookings.attendance');

// Packages: read with pt.view (or pt.sessions, pt.manage); their names, sessions and prices change with pt.manage only.
Route::get('/pt-packages', [PtPackageController::class, 'index'])->middleware('can:pt.records')->name('pt-packages.index');
Route::resource('pt-packages', PtPackageController::class)->only(['store', 'update', 'destroy'])->middleware('can:pt.manage');
// Subscriptions and sessions: read with pt.view (a trainer sees their own), scheduled with pt.sessions or pt.manage.
Route::get('/pt', [PtController::class, 'index'])->middleware('can:pt.records')->name('pt.index');
Route::post('/pt/{subscription}/sessions', [PtController::class, 'schedule'])->middleware('can:pt.schedule')->name('pt.schedule');
// Selling a package is a permission of its own (the point of sale sells them too, nutrition packages included).
Route::post('/members/{member}/pt', [PtController::class, 'store'])->middleware('can:pt.sell')->name('pt.store');
// Closed by whoever marks attendance, or by the nutritionist for her own follow-ups (pt.close; the controller still
// allows a trainer or nutritionist only her own sessions, and cancelling only to pt.schedule).
Route::post('/pt-sessions/{ptSession}/close', [PtController::class, 'close'])->middleware('can:pt.close')->name('pt.close');

// ─── Nutrition ─────────────────────────────────────────────────────────
// The nutritionist's page: the nutrition packages' subscribers assigned to her (nutrition.view) or all (view_all),
// scoped in the query; one outside her scope is 404.
Route::get('/nutrition', [NutritionController::class, 'index'])->middleware('can:nutrition.access')->name('nutrition.index');
Route::get('/nutrition/{subscription}', [NutritionController::class, 'show'])->whereNumber('subscription')->middleware('can:nutrition.access')->name('nutrition.show');
// Her file (#290): written by whoever NutritionAccess lets write it (404 without access, 403 read-only).
Route::put('/nutrition/members/{member}/profile', [NutritionFileController::class, 'saveProfile'])->whereNumber('member')->middleware('can:nutrition.access')->name('nutrition.profile');
Route::post('/nutrition/members/{member}/measurements', [NutritionFileController::class, 'storeMeasurement'])->whereNumber('member')->middleware('can:nutrition.access')->name('nutrition.measurements.store');
Route::post('/nutrition/members/{member}/plans', [NutritionFileController::class, 'storePlan'])->whereNumber('member')->middleware('can:nutrition.access')->name('nutrition.plans.store');
Route::get('/nutrition/plans/{plan}/print', [NutritionFileController::class, 'printPlan'])->whereNumber('plan')->middleware('can:nutrition.access')->name('nutrition.plans.print');
// «ابدئي الجلسة»: record the follow-up's visit and close it; and her own bookings, for her own packages only.
Route::get('/nutrition/sessions/{ptSession}', [NutritionVisitController::class, 'create'])->middleware('can:nutrition.access')->name('nutrition.visit.create');
Route::post('/nutrition/sessions/{ptSession}', [NutritionVisitController::class, 'store'])->middleware('can:nutrition.access')->name('nutrition.visit.store');
Route::post('/nutrition/{subscription}/sessions', [NutritionVisitController::class, 'book'])->whereNumber('subscription')->middleware('can:nutrition.access')->name('nutrition.book');

// ─── Training files ────────────────────────────────────────────────────
// The trainer's trainees (training.files: the members of her own training packages) or every member (view_all),
// scoped by TrainingAccess; a member outside it is 404. Every write and the print check it again.
Route::get('/training', [TrainingController::class, 'index'])->middleware('can:training.access')->name('training.index');
Route::get('/training/members/{member}', [TrainingController::class, 'show'])->whereNumber('member')->middleware('can:training.access')->name('training.show');
Route::put('/training/members/{member}/profile', [TrainingFileController::class, 'saveProfile'])->whereNumber('member')->middleware('can:training.access')->name('training.profile');
Route::post('/training/members/{member}/measurements', [TrainingFileController::class, 'storeMeasurement'])->whereNumber('member')->middleware('can:training.access')->name('training.measurements.store');
Route::post('/training/members/{member}/programs', [TrainingFileController::class, 'storeProgram'])->whereNumber('member')->middleware('can:training.access')->name('training.programs.store');
Route::post('/training/members/{member}/logs', [TrainingFileController::class, 'storeLog'])->whereNumber('member')->middleware('can:training.access')->name('training.logs.store');
Route::get('/training/programs/{program}/print', [TrainingFileController::class, 'printProgram'])->whereNumber('program')->middleware('can:training.access')->name('training.programs.print');

// ─── Access ────────────────────────────────────────────────────────────
Route::get('/checkins', [CheckInController::class, 'index'])->middleware('can:checkin.view')->name('checkins.index');
Route::post('/checkins', [CheckInController::class, 'store'])->middleware(['can:checkin.perform', 'throttle:120,1'])->name('checkins.store');
// Access devices are one of the integrations: their screen lives under /integrations/devices (route names kept).
Route::prefix('integrations')->middleware('can:devices.manage')->group(function () {
    Route::post('/devices/staff-credentials', [DeviceController::class, 'storeStaffCredential'])->name('devices.staff-credentials');
    Route::delete('/devices/staff-credentials/{credential}', [DeviceController::class, 'destroyStaffCredential'])->name('devices.staff-credentials.destroy');
    Route::resource('devices', DeviceController::class)->except(['show', 'create', 'edit']);
    Route::post('/devices/{device}/token', [DeviceController::class, 'token'])->name('devices.token');
    Route::post('/devices/{device}/simulate', [DeviceController::class, 'simulate'])->middleware('throttle:60,1')->name('devices.simulate');
    Route::post('/devices/{device}/command', [DeviceController::class, 'command'])->middleware('throttle:10,1')->name('devices.command');
});
Route::redirect('/devices', '/app/integrations/devices');
Route::get('/staff-attendance', [StaffAttendanceController::class, 'index'])->middleware('can:staff_attendance.view')->name('staff-attendance.index');
Route::post('/staff-attendance/punch', [StaffAttendanceController::class, 'punch'])->name('staff-attendance.punch');
Route::put('/staff-attendance/{attendance}', [StaffAttendanceController::class, 'update'])->whereNumber('attendance')->middleware('can:staff_attendance.manage')->name('staff-attendance.update');

// ─── Staff shifts (2026-12-09) ─────────────────────────────────────────
// «دوامي»: any account linked to an employee file (the controller answers 404 without one); no permission.
Route::get('/my-shifts', [MyShiftsController::class, 'index'])->name('my-shifts');
Route::post('/my-shifts/requests', [MyShiftsController::class, 'store'])->middleware('throttle:30,1')->name('my-shifts.requests.store');
Route::post('/my-shifts/requests/{shiftRequest}/answer', [MyShiftsController::class, 'answer'])->whereNumber('shiftRequest')->name('my-shifts.requests.answer');
Route::post('/my-shifts/requests/{shiftRequest}/withdraw', [MyShiftsController::class, 'withdraw'])->whereNumber('shiftRequest')->name('my-shifts.requests.withdraw');
Route::get('/shifts', [RosterController::class, 'today'])->middleware('can:staff_shifts.view')->name('shifts.today');
Route::get('/shifts/roster', [RosterController::class, 'index'])->middleware('can:staff_shifts.view')->name('shifts.roster');
Route::get('/shifts/requests', [ShiftRequestController::class, 'index'])->middleware('can:shifts.requests')->name('shifts.requests');
// Decided by staff_shifts.manage, a punch correction by staff_attendance.manage (ShiftRequestService::mayDecide).
Route::post('/shifts/requests/{shiftRequest}/approve', [ShiftRequestController::class, 'approve'])->whereNumber('shiftRequest')->middleware('can:shifts.decide')->name('shifts.requests.approve');
Route::post('/shifts/requests/{shiftRequest}/reject', [ShiftRequestController::class, 'reject'])->whereNumber('shiftRequest')->middleware('can:shifts.decide')->name('shifts.requests.reject');
Route::middleware('can:staff_shifts.manage')->group(function () {
    Route::post('/shifts/definitions', [ShiftController::class, 'store'])->name('shifts.definitions.store');
    Route::put('/shifts/definitions/{shift}', [ShiftController::class, 'update'])->whereNumber('shift')->name('shifts.definitions.update');
    Route::post('/shifts/definitions/{shift}/archive', [ShiftController::class, 'archive'])->whereNumber('shift')->name('shifts.definitions.archive');
    Route::put('/shifts/pattern', [RosterController::class, 'pattern'])->name('shifts.pattern');
    Route::post('/shifts/days', [RosterController::class, 'assign'])->name('shifts.days.assign');
    Route::post('/shifts/days/swap', [RosterController::class, 'swap'])->name('shifts.days.swap');
    Route::patch('/shifts/days/{day}', [RosterController::class, 'update'])->whereNumber('day')->name('shifts.days.update');
    Route::delete('/shifts/days/{day}', [RosterController::class, 'remove'])->whereNumber('day')->name('shifts.days.remove');
    Route::post('/shifts/closures', [RosterController::class, 'close'])->name('shifts.closures.store');
    Route::delete('/shifts/closures/{closure}', [RosterController::class, 'reopen'])->whereNumber('closure')->name('shifts.closures.destroy');
});

// Loyalty points: the rules, and a member's points.
Route::get('/settings/loyalty', [LoyaltyController::class, 'edit'])->middleware('can:settings.manage')->name('settings.loyalty');
Route::put('/settings/loyalty', [LoyaltyController::class, 'update'])->middleware('can:settings.manage')->name('settings.loyalty.update');
Route::post('/members/{member}/loyalty/redeem', [LoyaltyController::class, 'redeem'])->middleware(['can:members.manage', 'throttle:20,1'])->name('members.loyalty.redeem');
Route::post('/members/{member}/loyalty/adjust', [LoyaltyController::class, 'adjust'])->middleware(['can:members.manage', 'throttle:20,1'])->name('members.loyalty.adjust');
