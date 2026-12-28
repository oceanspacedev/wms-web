<?php

use App\Filament\Auth\Pages\PhoneLogin;
use App\Http\Controllers\DealerReturnController;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect('admin');
});

Route::get('/phone-login', PhoneLogin::class)
    ->middleware([
        DisableBladeIconComponents::class,
        DispatchServingFilamentEvent::class,
    ])
    ->name('phone-login');

Route::prefix('retur')->name('returns.')->controller(DealerReturnController::class)->group(function (): void {
    Route::get('/', 'create')->name('create');
    Route::post('/', 'store')->middleware('throttle:10,1')->name('store');
    Route::get('cek', 'track')->name('track');
    Route::post('cek/otp', 'sendTrackOtp')->middleware('throttle:10,1')->name('track.otp');
    Route::post('cek/verifikasi', 'verifyTrackOtp')->middleware('throttle:10,1')->name('track.verify');
    Route::post('cek/keluar', 'logoutTrack')->name('track.logout');
    Route::get('form/{depo?}', fn () => to_route('returns.create'));
    Route::get('status/{claim:token}', 'status')->whereUuid('claim')->name('status');
    Route::get('status/{claim:token}/cetak', 'printForm')->whereUuid('claim')->name('print');
    Route::get('status/{claim:token}/formulir.pdf', 'downloadPdf')->whereUuid('claim')->middleware('throttle:20,1,return-pdf')->name('pdf');
    Route::get('status/{claim:token}/formulir', 'confirmationPage')->whereUuid('claim')->name('confirmation');
    Route::post('status/{claim:token}/formulir', 'confirmShipment')->whereUuid('claim')->middleware('throttle:10,1,return-confirmation')->name('confirm');
    Route::get('status/{claim:token}/formulir.docx', 'downloadForm')->whereUuid('claim')->name('word');
    Route::get('status/{claim:token}/foto-pemeriksaan', 'inspectionPhoto')->whereUuid('claim')->name('inspection-photo');
    Route::get('status/{claim:token}/formulir-final', 'finalForm')->whereUuid('claim')->name('final-form');
    Route::post('status/{claim:token}', 'revise')->whereUuid('claim')->middleware('throttle:10,1')->name('revise');
    Route::get('bukti/{claim}/{key}', 'evidence')->name('evidence');
});
