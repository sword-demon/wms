<?php

use App\Services\StockReservationService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('stock-reservations:expire', function (StockReservationService $service): void {
    $this->info('过期预占已释放：'.$service->expire());
})->purpose('释放已经过期的库存预占');

Schedule::command('stock-reservations:expire')->everyMinute()->withoutOverlapping();
