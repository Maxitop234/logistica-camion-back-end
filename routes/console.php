<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Donde haya scheduler (`schedule:work` o cron) la limpieza corre sola; en Render se hace al finalizar rutas.
Schedule::command('ecoruta:limpiar-gps')->dailyAt('03:30');
