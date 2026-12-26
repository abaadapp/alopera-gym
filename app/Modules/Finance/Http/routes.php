<?php

use App\Modules\Finance\Http\Controllers\CashShiftController;
use App\Modules\Finance\Http\Controllers\CreditNoteController;
use App\Modules\Finance\Http\Controllers\DuesController;
use App\Modules\Finance\Http\Controllers\ExpenseController;
use App\Modules\Finance\Http\Controllers\FixedAssetController;
use App\Modules\Finance\Http\Controllers\InvoiceController;
use App\Modules\Finance\Http\Controllers\PaymentController;
use App\Modules\Finance\Http\Controllers\RecurringExpenseController;
use App\Modules\Finance\Http\Controllers\RevenueDeviceController;
use App\Modules\Payments\Http\Controllers\PaymentReviewController;
use Illuminate\Support\Facades\Route;

Route::get('/invoices', [InvoiceController::class, 'index'])->middleware('can:invoices.view')->name('invoices.index');
Route::get('/invoices/create', [InvoiceController::class, 'create'])->middleware('can:invoices.manage')->name('invoices.create');
Route::post('/invoices', [InvoiceController::class, 'store'])->middleware('can:invoices.manage')->name('invoices.store');
// The manual invoice's live paper while it is filled in (nothing saved).
Route::post('/invoices/preview', [InvoiceController::class, 'preview'])->middleware(['can:invoices.manage', 'throttle:120,1'])->name('invoices.preview');
// A saved draft: reopened in the editor, saved again or issued, or thrown away (drafts are not invoices yet: their own key).
Route::get('/invoices/drafts/{draft}/edit', [InvoiceController::class, 'edit'])->whereNumber('draft')->middleware('can:invoices.manage')->name('invoices.drafts.edit');
Route::post('/invoices/drafts/{draft}', [InvoiceController::class, 'update'])->whereNumber('draft')->middleware('can:invoices.manage')->name('invoices.drafts.update');
Route::delete('/invoices/drafts/{draft}', [InvoiceController::class, 'discard'])->whereNumber('draft')->middleware('can:invoices.manage')->name('invoices.drafts.discard');
Route::get('/invoices/attachments/{attachment}', [InvoiceController::class, 'attachment'])->whereNumber('attachment')->middleware('can:invoices.view')->name('invoices.attachments.show');
Route::get('/invoices/{invoice}', [InvoiceController::class, 'show'])->middleware('can:invoices.view')->name('invoices.show');
Route::get('/invoices/{invoice}/print', [InvoiceController::class, 'print'])->middleware(['can:invoices.view', 'can:papers.print'])->name('invoices.print');
Route::post('/invoices/{invoice}/void', [InvoiceController::class, 'void'])->middleware('can:invoices.void')->name('invoices.void');
Route::post('/invoices/{invoice}/send', [InvoiceController::class, 'send'])->middleware('can:whatsapp.send')->name('invoices.send');
Route::post('/invoices/{invoice}/send-pdf', [InvoiceController::class, 'sendPdf'])->middleware(['can:whatsapp.send', 'throttle:20,1'])->name('invoices.send-pdf');

// Partial refunds: a credit note lowers what is owed; paying money back is a separate, capped step.
Route::post('/invoices/{invoice}/credit-notes', [CreditNoteController::class, 'store'])->middleware('can:invoices.credit')->name('credit-notes.store');
Route::post('/credit-notes/{creditNote}/refund', [CreditNoteController::class, 'refund'])->middleware('can:payments.refund')->name('credit-notes.refund');
Route::get('/credit-notes/{creditNote}/print', [CreditNoteController::class, 'print'])->middleware(['can:invoices.view', 'can:papers.print'])->name('credit-notes.print');

Route::get('/payments', [PaymentController::class, 'index'])->middleware('can:invoices.view')->name('payments.index');
Route::post('/invoices/{invoice}/payments', [PaymentController::class, 'store'])->middleware('can:payments.record')->name('payments.store');
Route::post('/payments/{payment}/confirm', [PaymentController::class, 'confirm'])->middleware('can:payments.confirm')->name('payments.confirm');
Route::post('/payments/{payment}/reject', [PaymentController::class, 'reject'])->middleware('can:payments.confirm')->name('payments.reject');
Route::post('/payments/{payment}/cancel', [PaymentController::class, 'cancel'])->middleware(['can:payments.cancel', 'throttle:20,1'])->name('payments.cancel');
// A customer's credit (money received and not applied): applied to another invoice of theirs, or paid back.
Route::post('/payments/{payment}/allocate', [PaymentController::class, 'allocate'])->middleware(['can:payments.record', 'throttle:20,1'])->name('payments.allocate');
Route::post('/payments/{payment}/refund-credit', [PaymentController::class, 'refundCredit'])->middleware(['can:payments.refund', 'throttle:20,1'])->name('payments.refund-credit');
// Paymob money confirmed but not matching its invoice (PaymentReview): closing its review moves no money.
Route::post('/payment-reviews/{paymentReview}/close', [PaymentReviewController::class, 'close'])->whereNumber('paymentReview')->middleware(['can:payments.review', 'throttle:30,1'])->name('payment-reviews.close');
Route::get('/payments/{payment}/receipt', [PaymentController::class, 'receipt'])->middleware('can:papers.print')->name('payments.receipt');
Route::get('/payments/{payment}/proof', [PaymentController::class, 'proof'])->middleware('can:invoices.view')->name('payments.proof');

// The cash drawer's shifts: viewing with cash_shifts.view or .manage (checked in the controller), acting with .manage.
// Whoever holds the drawer (cash_shifts.own, 2026-12-09) opens, sees and closes her own shift only («ورديتي»): opening
// and closing check either permission in the controller; moving cash stays .manage.
Route::get('/cash-shifts', [CashShiftController::class, 'index'])->name('cash-shifts.index');
Route::get('/my-cash-shift', [CashShiftController::class, 'mine'])->middleware('can:cash_shifts.own')->name('my-cash-shift');
Route::get('/cash-shifts/{shift}', [CashShiftController::class, 'show'])->whereNumber('shift')->name('cash-shifts.show');
Route::middleware('throttle:30,1')->group(function () {
    Route::post('/cash-shifts', [CashShiftController::class, 'store'])->name('cash-shifts.store');
    Route::post('/cash-shifts/{shift}/movements', [CashShiftController::class, 'move'])->middleware('can:cash_shifts.manage')->whereNumber('shift')->name('cash-shifts.move');
    Route::post('/cash-shifts/{shift}/close', [CashShiftController::class, 'close'])->whereNumber('shift')->name('cash-shifts.close');
});

Route::get('/dues', DuesController::class)->middleware('can:dues.view')->name('dues');
Route::post('/dues/{invoice}/remind', [DuesController::class, 'remind'])->middleware(['can:dues.view', 'can:whatsapp.send', 'throttle:30,1'])->name('dues.remind');

// «الأصول الثابتة» (2026-12-11): the register, seen with assets.view; changed with assets.manage. Updates are POST so a
// replacement photo or document can travel as multipart form data.
Route::middleware('can:assets.view')->group(function () {
    Route::get('/fixed-assets', [FixedAssetController::class, 'index'])->name('fixed-assets.index');
    Route::get('/fixed-assets/{fixedAsset}', [FixedAssetController::class, 'show'])->whereNumber('fixedAsset')->name('fixed-assets.show');
    Route::get('/fixed-assets/{fixedAsset}/file', [FixedAssetController::class, 'file'])->whereNumber('fixedAsset')->name('fixed-assets.file');
});
Route::middleware(['can:assets.manage', 'throttle:60,1'])->group(function () {
    Route::post('/fixed-assets', [FixedAssetController::class, 'store'])->name('fixed-assets.store');
    Route::post('/fixed-assets/{fixedAsset}', [FixedAssetController::class, 'update'])->whereNumber('fixedAsset')->name('fixed-assets.update');
    Route::post('/fixed-assets/{fixedAsset}/retire', [FixedAssetController::class, 'retire'])->whereNumber('fixedAsset')->name('fixed-assets.retire');
    Route::post('/fixed-assets/{fixedAsset}/maintenances', [FixedAssetController::class, 'storeMaintenance'])->whereNumber('fixedAsset')->name('fixed-assets.maintenances.store');
});

// «الأجهزة» (2026-12-26): what the bank paid in for each machine. The desk checks (.check) and is sent neither the
// balance nor any other line; the statement, the machines and undoing a check are .manage.
Route::middleware('can:revenue_devices.check')->group(function () {
    Route::get('/revenue-devices', [RevenueDeviceController::class, 'index'])->name('revenue-devices.index');
    Route::post('/revenue-devices/deposits/{deposit}/check', [RevenueDeviceController::class, 'check'])->whereNumber('deposit')->middleware('throttle:60,1')->name('revenue-devices.check');
});
Route::middleware(['can:revenue_devices.manage', 'throttle:30,1'])->group(function () {
    Route::post('/revenue-devices', [RevenueDeviceController::class, 'store'])->name('revenue-devices.store');
    Route::post('/revenue-devices/statement', [RevenueDeviceController::class, 'statement'])->name('revenue-devices.statement');
    Route::put('/revenue-devices/{device}', [RevenueDeviceController::class, 'update'])->whereNumber('device')->name('revenue-devices.update');
    Route::post('/revenue-devices/deposits/{deposit}/ignore', [RevenueDeviceController::class, 'ignore'])->whereNumber('deposit')->name('revenue-devices.ignore');
    Route::post('/revenue-devices/deposits/{deposit}/reopen', [RevenueDeviceController::class, 'reopen'])->whereNumber('deposit')->name('revenue-devices.reopen');
});

Route::middleware('can:expenses.manage')->group(function () {
    Route::get('/expenses/export', [ExpenseController::class, 'export'])->middleware('throttle:exports')->name('expenses.export');
    Route::post('/expense-categories', [ExpenseController::class, 'storeCategory'])->name('expense-categories.store');
    Route::get('/expenses/{expense}/attachment', [ExpenseController::class, 'attachment'])->name('expenses.attachment');
    Route::resource('expenses', ExpenseController::class)->except(['show', 'create', 'edit']);
    // «المصاريف الثابتة» (2026-12-11): the bills paid on a schedule and their dues («دُفع», «تخطي»).
    Route::get('/recurring-expenses', [RecurringExpenseController::class, 'index'])->name('recurring-expenses.index');
    Route::middleware('throttle:30,1')->group(function () {
        Route::post('/recurring-expenses', [RecurringExpenseController::class, 'store'])->name('recurring-expenses.store');
        Route::put('/recurring-expenses/{recurringExpense}', [RecurringExpenseController::class, 'update'])->whereNumber('recurringExpense')->name('recurring-expenses.update');
        Route::post('/recurring-expenses/{recurringExpense}/active', [RecurringExpenseController::class, 'setActive'])->whereNumber('recurringExpense')->name('recurring-expenses.active');
        Route::post('/recurring-expenses/dues/{due}/pay', [RecurringExpenseController::class, 'pay'])->whereNumber('due')->name('recurring-expenses.pay');
        Route::post('/recurring-expenses/dues/{due}/skip', [RecurringExpenseController::class, 'skip'])->whereNumber('due')->name('recurring-expenses.skip');
    });
});
