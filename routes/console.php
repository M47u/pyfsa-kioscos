<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Backup diario de TODAS las bases (ver CLAUDE.md, "Backups"). Requiere el cron
// de `schedule:run` cada minuto en el hosting.
Schedule::command('backups:ejecutar')->dailyAt('03:00')->withoutOverlapping();
