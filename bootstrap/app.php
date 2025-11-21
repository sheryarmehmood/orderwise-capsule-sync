<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Configuration\Configuration;
use Illuminate\Console\Scheduling\Schedule;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })
    // ->withSchedules(function (Schedule $schedule) {
    //     // Run your sync command 4 times a day (every 6 hours)
    //     // $schedule->command('sync:customers')->cron('0 */6 * * *');
    //     App\Schedules\SyncSchedules::class,
    // })->create();
  ->withSchedule(function (Schedule $schedule) {
        // Call your custom schedule class
        (new App\Schedules\SyncSchedules())($schedule);
    })
    ->create();