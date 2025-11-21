<?php

namespace App\Schedules;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Storage;

class SyncSchedules
{
    /**
     * Define the application's command schedule.
     */
    public function __invoke(Schedule $schedule): void
    {
        // Set timezone explicitly for local (Pakistan)
        // $timezone = 'Asia/Karachi';

        // ───────────── Cycle 1 ─────────────
        $schedule->command('sync:customers')
            ->dailyAt('00:00')
            // ->timezone($timezone)
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/customers_cycle1.log'));

        $schedule->command('sync:bulk-historic-sales --startYear=2023 --endYear=2025')
            ->dailyAt('05:00')
            // ->timezone($timezone)
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/sales_cycle1.log'));

        // ───────────── Cycle 2 ─────────────
        $schedule->command('sync:customers')
            ->dailyAt('08:00')
            // ->timezone($timezone)
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/customers_cycle2.log'));

        $schedule->command('sync:bulk-historic-sales --startYear=2023 --endYear=2025')
            ->dailyAt('13:00')
            // ->timezone($timezone)
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/sales_cycle2.log'));

        // ───────────── Cycle 3 ─────────────
        $schedule->command('sync:customers')
            ->dailyAt('16:00')
            // ->timezone($timezone)
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/customers_cycle3.log'));

        $schedule->command('sync:bulk-historic-sales --startYear=2023 --endYear=2025')
            ->dailyAt('20:30')
            // ->timezone($timezone)
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/sales_cycle3.log'));
    }
}
