<?php

use Illuminate\Support\Facades\Route;
use ayanjitshome\AudioCaptcha\Http\Controllers\CaptchaController;

Route::prefix('custom-captcha')
    ->name('custom-captcha.')
    ->middleware(['web', 'throttle:30,1'])
    ->group(function () {
        Route::get('/challenge', [CaptchaController::class, 'show'])->name('challenge');
        Route::post('/verify', [CaptchaController::class, 'verify'])->name('verify');
    });
