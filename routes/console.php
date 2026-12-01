<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Verifikasi foto nota surat jalan bertahap. Saklar, interval, dan jumlah per putaran diatur di panel
// (Pengaturan AI); command keluar tanpa kerja bila mati atau belum waktunya.
Schedule::command('surat-jalan:verify-nota --scheduled')
    ->everyMinute()
    ->withoutOverlapping(60)
    ->runInBackground();
