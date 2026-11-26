<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel {

    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [

    \App\Console\Commands\CheckVoucherExpiry::class, //register the custom commends that need to be executed by this kernel
    
    ];

    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule) {
        
        $schedule->command('vouchers:check-expiry')
        ->everyFifteenMinutes()
        ->between('9:00', '9:15') // Active window ->between('9:00', '9:15')
        ->timezone('Africa/Brazzaville')
        ->sendOutputTo(storage_path('logs/voucher-scheduler.log'));
        //->quietOnOutput(); // Optional: Reduce log noise

        //Deduct Yearly Account Maintenance Fee
        //$schedule->call(new \App\Cronjobs\YearlyMaintenanceFeePosting)->hourly();

        $schedule->job(new \App\Jobs\RetireOldVouchersJob())->dailyAt('00:30'); //retires vouchers older than one year just after midnight
        $schedule->command('bulk-voucher-sms:recover-queued')
            ->everyMinute()
            ->withoutOverlapping(5)
            ->timezone('Africa/Brazzaville');

        $schedule->command('customer-voucher-batch-sms:recover-queued')
            ->everyMinute()
            ->withoutOverlapping(5)
            ->timezone('Africa/Brazzaville');
    }

    /**
     * Get the timezone that should be used by default for scheduled events.
     *
     * @return \DateTimeZone|string|null
     */
    protected function scheduleTimezone()
    {
        return 'Africa/Brazzaville'; // Set it to your correct timezone
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands() {
        $this->load(__DIR__ . '/Commands');

        require base_path('routes/console.php');
    }
}
