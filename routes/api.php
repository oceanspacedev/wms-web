<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CorrectionApiController;
use App\Http\Controllers\Api\V1\HomeApiController;
use App\Http\Controllers\Api\V1\PurchaseOrderApiController;
use App\Http\Controllers\Api\V1\TrackingOrderApiController;
use App\Http\Controllers\Api\V1\UserProfileApiController;
use App\Http\Controllers\TelegramBridgeController;
use App\Http\Controllers\TelegramWebhookController;
use Illuminate\Support\Facades\Route;

// Pesan dari bot Telegram; dicek lewat secret header, bukan login
Route::post('/telegram/webhook', TelegramWebhookController::class)->name('telegram.webhook');

// Bot Telegram gabungan (web lain pemilik bot) meneruskan pesan WMS ke sini; dicek lewat token integrasi
Route::post('/telegram-bridge', TelegramBridgeController::class)->middleware('throttle:120,1')->name('telegram.bridge');

Route::middleware('throttle:api-login')->group(function (): void {
    Route::post('/login', [AuthController::class, 'login'])->name('auth.login');
    Route::post('/login/whatsapp', [AuthController::class, 'requestWhatsAppOtp'])->name('auth.whatsapp.request');
    Route::post('/login/whatsapp/verify', [AuthController::class, 'verifyWhatsAppOtp'])->name('auth.whatsapp.verify');
});

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/me', [AuthController::class, 'me'])->name('auth.me');
    Route::get('/user', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout'])->name('auth.logout');

    Route::match(['put', 'patch'], '/me', [UserProfileApiController::class, 'update'])->name('profile.update');
    Route::match(['put', 'patch'], '/user', [UserProfileApiController::class, 'update']);
    Route::post('/me/photo', [UserProfileApiController::class, 'updatePhoto'])->name('profile.photo');
    Route::post('/user/photo', [UserProfileApiController::class, 'updatePhoto']);
    Route::post('/me/whatsapp/request-otp', [UserProfileApiController::class, 'requestWhatsAppOtp'])->name('profile.whatsapp.request');
    Route::post('/user/whatsapp/request-otp', [UserProfileApiController::class, 'requestWhatsAppOtp']);
    Route::post('/me/whatsapp/verify-otp', [UserProfileApiController::class, 'verifyWhatsAppOtp'])->name('profile.whatsapp.verify');
    Route::post('/user/whatsapp/verify-otp', [UserProfileApiController::class, 'verifyWhatsAppOtp']);
    Route::delete('/me', [UserProfileApiController::class, 'destroy'])->name('profile.destroy');
    Route::delete('/user', [UserProfileApiController::class, 'destroy']);

    Route::get('/home/today', [HomeApiController::class, 'today'])->name('home.today');

    Route::get('/courier/drivers', [TrackingOrderApiController::class, 'drivers'])->name('courier.drivers');
    Route::get('/courier/summary', [TrackingOrderApiController::class, 'courierSummary'])->name('courier.summary');

    Route::get('/badan-usaha', [TrackingOrderApiController::class, 'badanUsaha'])->name('badan-usaha.index');

    Route::get('/tracking-orders', [TrackingOrderApiController::class, 'index'])->name('tracking-orders.index');
    Route::post('/tracking-orders', [TrackingOrderApiController::class, 'store'])->name('tracking-orders.store');
    // Document numbers may contain slashes (SJ/MKM/0042), so the lookup segment takes the rest of the path.
    Route::get('/tracking-orders/by-sj/{no_sj}', [TrackingOrderApiController::class, 'findByNoSj'])->where('no_sj', '.+')->name('tracking-orders.by-sj');
    Route::get('/tracking-orders/{trackingOrder}', [TrackingOrderApiController::class, 'show'])->name('tracking-orders.show');
    Route::post('/tracking-orders/{trackingOrder}/corrections', [CorrectionApiController::class, 'storeForTrackingOrder'])->name('tracking-orders.corrections.store');

    Route::get('/arsip-purchase-orders', [PurchaseOrderApiController::class, 'arsipPurchaseOrders'])->name('arsip-purchase-orders.index');
    Route::get('/purchase-orders', [PurchaseOrderApiController::class, 'index'])->name('purchase-orders.index');
    Route::post('/purchase-orders', [PurchaseOrderApiController::class, 'store'])->name('purchase-orders.store');
    Route::get('/purchase-orders/{purchaseOrder}', [PurchaseOrderApiController::class, 'show'])->whereNumber('purchaseOrder')->name('purchase-orders.show');
    Route::post('/purchase-orders/{purchaseOrder}/corrections', [CorrectionApiController::class, 'storeForPurchaseOrder'])->whereNumber('purchaseOrder')->name('purchase-orders.corrections.store');
    Route::get('/purchase-orders/by-po/{noPo}', [PurchaseOrderApiController::class, 'findByNoPo'])->where('noPo', '.+')->name('purchase-orders.by-po');
    Route::post('/corrections/{correction}/cancel', [CorrectionApiController::class, 'cancel'])->whereNumber('correction')->name('corrections.cancel');
    Route::get('/purchase-orders/by-do/{noDo}', [PurchaseOrderApiController::class, 'findByNoDo'])->where('noDo', '.+')->name('purchase-orders.by-do');
});
