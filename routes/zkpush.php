<?php

use App\Modules\Gym\Http\Controllers\Api\ZkPushController;
use Illuminate\Support\Facades\Route;

/*
| ZKTeco PUSH (ADMS / Cloud Server) devices — see docs/DEVICES.md. The device listed in the panel by its serial number
| shakes hands, describes itself and keeps in touch over HTTPS. No command is ever sent to it (phase 1).
*/
Route::match(['GET', 'POST'], '/iclock/{path}', ZkPushController::class)
    ->where('path', '[A-Za-z0-9_.-]+')
    ->name('zkpush');
