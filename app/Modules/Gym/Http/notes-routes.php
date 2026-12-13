<?php

use App\Modules\Gym\Http\Controllers\TeamNoteController;
use Illuminate\Support\Facades\Route;

/*
| «ملاحظات الفريق» (owner's request, 2026-12-12): at /note — the short address the owner sends the team — with the panel's
| own guards (routes/web.php). Every staff role opens it, adds a problem, edits its text and changes its status
| (notes.view; owner's decision 2026-12-13); the owner and the manager also delete (notes.manage). Adding: 30 a minute a
| person (throttle:notes).
*/

Route::get('/', [TeamNoteController::class, 'index'])->middleware('can:notes.view')->name('index');
Route::get('/feed', [TeamNoteController::class, 'feed'])->middleware('can:notes.view')->name('feed');
Route::post('/', [TeamNoteController::class, 'store'])->middleware(['can:notes.view', 'throttle:notes'])->name('store');
Route::patch('/{note}', [TeamNoteController::class, 'update'])->whereNumber('note')->middleware('can:notes.view')->name('update');
Route::delete('/{note}', [TeamNoteController::class, 'destroy'])->whereNumber('note')->middleware('can:notes.manage')->name('destroy');
