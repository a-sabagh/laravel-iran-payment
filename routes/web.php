<?php

use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use IRPayment\Http\Controllers\PaykanPaymentController;
use IRPayment\Http\Controllers\PaymentController;
use IRPayment\Http\Controllers\PaypingPaymentController;
use IRPayment\Http\Controllers\ZarinpalPaymentController;
use IRPayment\Http\Controllers\ZibalPaymentController;

Route::get('payment/zarinpal/verify', [ZarinpalPaymentController::class, 'verify'])
    ->name('payment.zarinpal.verify');

Route::get('payment/payping/verify', [PaypingPaymentController::class, 'verify'])
    ->name('payment.payping.verify');

Route::get('payment/paykan/verify', [PaykanPaymentController::class, 'verify'])
    ->name('payment.paykan.verify');

Route::get('payment/zibal/verify', [ZibalPaymentController::class, 'verify'])
    ->name('payment.zibal.verify');

Route::get('payment/details/{payment}', [PaymentController::class, 'details'])
    ->name('payment.details')
    ->middleware([SubstituteBindings::class]);
