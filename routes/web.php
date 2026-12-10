<?php

use App\Http\Controllers\Api\V1\AdmsController;
use App\Http\Controllers\Api\V1\MfaController;
use App\Http\Controllers\Api\V1\PasswordRecoveryController;
use App\Http\Controllers\Auth\LoginRequirementsController;
use App\Http\Controllers\Auth\AuthenticatedSessionController as SecureAuthenticatedSessionController;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;

Route::post('/login', [AuthenticatedSessionController::class, 'store'])
    ->middleware(['guest:web', 'throttle:login'])->name('login.store');
Route::post('/auth/login-requirements', LoginRequirementsController::class)
    ->middleware('throttle:login-requirements')->name('login.requirements');
Route::post('/logout', [SecureAuthenticatedSessionController::class, 'destroy'])
    ->middleware('auth:web')->name('logout');
Route::post('/two-factor-challenge', [MfaController::class, 'challenge'])
    ->middleware(['guest:web', 'throttle:two-factor'])->name('two-factor.login.store');

Route::post('/forgot-password', [PasswordRecoveryController::class, 'forgot'])->middleware('throttle:5,1');
Route::post('/reset-password', [PasswordRecoveryController::class, 'reset'])->middleware('throttle:10,1');

Route::get('/iclock/cdata', [AdmsController::class, 'handshake'])->name('adms.handshake');
Route::post('/iclock/cdata', [AdmsController::class, 'cdata'])->name('adms.cdata');
Route::get('/iclock/getrequest', [AdmsController::class, 'getrequest'])->name('adms.getrequest');
Route::post('/iclock/devicecmd', [AdmsController::class, 'devicecmd'])->name('adms.devicecmd');

Route::get('/', function () {
    return view('welcome');
});
