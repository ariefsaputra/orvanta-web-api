<?php

use App\Http\Controllers\Api\V1\EmailVerificationController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'show'])
    ->middleware(['signed', 'throttle:email-verification-link'])
    ->name('verification.notice');

Route::post('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'confirm'])
    ->middleware(['signed', 'throttle:email-verification-link'])
    ->name('verification.confirmation');
