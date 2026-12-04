<?php

use App\Modules\Gym\Http\Controllers\Api\ZkPushCaptureController;
use Illuminate\Support\Facades\Route;

/*
| ZKTeco PUSH (ADMS / Cloud Server) — capture only, see docs/DEVICES.md. A listed device's requests are recorded and
| answered "OK"; nothing is sent to it and nothing in the club changes.
*/
Route::match(['GET', 'POST'], '/iclock/{path}', ZkPushCaptureController::class)
    ->where('path', '[A-Za-z0-9_.-]+')
    ->name('zkpush.capture');
