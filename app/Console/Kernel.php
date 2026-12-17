<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule)
    {
        $schedule->command('meeting:reminder')->everyMinute();
        $schedule->command('clinic:token-reminders')->everyMinute()->withoutOverlapping(5);
        $schedule->command('subscriptions:reconcile')->everyTenMinutes()->withoutOverlapping(15);
        $schedule->command('appointment:review-reminder')->everyMinute(); 
        $schedule->command('reset:bookcount')->daily();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}