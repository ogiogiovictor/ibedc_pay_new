<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Carbon\Carbon;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // $schedule->command('inspire')->hourly();


        $schedule->command('app:get-customerpull')->weekly()->withoutOverlapping();

        $schedule->command('app:get-customerpull')->hourly()->withoutOverlapping();

        //Remove this before you leave the office, this is just for testing purposes
        $schedule->command('app:get-ubvs-customers')->twiceDaily(8, 18)->withoutOverlapping();

        $schedule->command('app:programme-meter')->hourly()->withoutOverlapping();

        // Weekly programmed-meters report (Excel + email), every Sunday night, for the current month.
        $schedule->command('app:programme-meter --weekly-report')
            ->weeklyOn(0, '23:00')
            ->timezone('Africa/Lagos');

        // On the first Sunday of the month, also send last month's final report — its last
        // few days usually fall after its last Sunday and would otherwise never be reported.
        $lastMonth = Carbon::now('Africa/Lagos')->startOfMonth()->subMonth();
        $schedule->command("app:programme-meter --weekly-report --year={$lastMonth->year} --month={$lastMonth->month}")
            ->weeklyOn(0, '23:00')
            ->timezone('Africa/Lagos')
            ->when(fn () => Carbon::now('Africa/Lagos')->day <= 7);

       // $schedule->command('app:programme-old-accounts')->dailyAt('06:00');
       // $schedule->command('app:programme-disrep-meters')->twiceDaily(8, 18)->withoutOverlapping();

       // Runs hourly; each command itself emails its error report only once on Monday, Wednesday and Friday.
       $schedule->command('app:programme-old-accounts')->hourly()->withoutOverlapping();
       //$schedule->command('app:programme-maf-meters')->hourly()->withoutOverlapping();
       $schedule->command('app:programme-maf-meters')->twiceDaily(8, 18)->withoutOverlapping();

        $schedule->command('app:programme-disrep-meters')
        ->twiceDaily(8, 18)
        ->withoutOverlapping()
        ->when(function () {
            $anchor = Carbon::parse('2026-08-24');
            return Carbon::now()->startOfDay()->diffInDays($anchor) % 2 === 0;
        });

        $schedule->command('app:programme-disrep-meters')->hourly()->withoutOverlapping();


        // $schedule->command('app:prepaid-look-up')
        //      ->withoutOverlapping()
        //      ->everyMinute();

        // $schedule->command('app:postpaid-look-up')
        //         ->withoutOverlapping()
        //         ->everyFifteenMinutes();

        // $schedule->command('app:payment-look-up')
        //         ->withoutOverlapping()
        //         ->everyFiveMinutes();  //everyTwoMinutes

        // $schedule->command('app:no-payment-provider')
        //         ->withoutOverlapping()
        //  
        //        ->everyTwoMinutes();

        $schedule->command('app:update-msms-meters')->hourly()->withoutOverlapping();

        $schedule->command('app:get-ubvs-customer-records')->weekly()->mondays()->at(rand(0, 23) . ':' . rand(0, 59));

        $schedule->command('app:clean-log')->dailyAt('02:00');

        $schedule->command('app:rejected-meter-request')->dailyAt('11:00');

        $schedule->command('app:generatemapid', [Carbon::now()->year, Carbon::now()->month])
                ->dailyAt('03:00')
                ->withoutOverlapping();

       

        $schedule->command('monitor:sql-connections')
                ->withoutOverlapping()
                ->everyFifteenMinutes();

        
        $schedule->command('app:export-paid-for-meter')->weekdays()->at('07:00')->withoutOverlapping();

        $schedule->command('sync:meter-status')
        ->twiceDaily(8, 18)
        ->withoutOverlapping()
        ->when(function () {
            $anchor = Carbon::parse('2026-08-24');
            return Carbon::now()->startOfDay()->diffInDays($anchor) % 2 === 0;
        });


         $schedule->command('app:pending-dtm-validation')
        ->twiceDaily(8, 18)
        ->withoutOverlapping()
        ->when(function () {
            $anchor = Carbon::parse('2026-10-01');
            return Carbon::now()->startOfDay()->diffInDays($anchor) % 2 === 0;
        });

        // $schedule->command('app:fcmbflutter-verify-transactions')
        //         ->withoutOverlapping()
        //         ->everyFiveMinutes();

        //  $schedule->command('app:prepaid-error-fix')
        //      ->withoutOverlapping()
        //      ->everyFiveMinutes();

        //  $schedule->command('app:prepaid-look-up-improve')
        //      ->withoutOverlapping()
        //      ->everyTwoMinutes();

        //   $schedule->command('app:resync-account-number')
        //      ->withoutOverlapping()
        //      ->everyFifteenMinutes();


        // $schedule->command('app:polaris-verify-payment')
        // ->withoutOverlapping()
        // ->cron('*/3 * * * *');

        // $schedule->command('app:create-stage-ems-accounts')
        //         ->withoutOverlapping()
        //         ->everyFifteenMinutes();

        //->appendOutputTo(storage_path('logs/polaris_verify.log'));

        // $schedule->command('app:polaris-verify-payment')
        //         ->withoutOverlapping()
        //         ->everyFiveMinutes();

        #$schedule->command('app:prepaid-look-up')->everyMinute();
        #$schedule->command('app:postpaid-look-up')->everyTwoMinutes();
        #$schedule->command('app:payment-look-up')->everyTwoMinutes();
       //$schedule->command('app:verifyfcmb-transaction')->everyTwoMinutes();  // app:fcmbflutter-verify-transactions
        #$schedule->command('app:clean-log')->dailyAt('02:00');
      // $schedule->command('app:failed-transactions')->everyFiveMinutes();
      // $schedule->command('app:postpaid-error-fix')->everyFiveMinutes();
      // $schedule->command('app:prepaid-error-fix')->everyFiveMinutes();
       //$schedule->command('app:weekly-payment-checkup')->weekly()->mondays()->at(rand(0, 23) . ':' . rand(0, 59));
      // $schedule->command('telescope:prune')->daily();  app:prepaid-error-fix
        
       //Enable task scheduler logging
       $schedule->exec('echo "Task Scheduler Ran: $(date)" >> /var/www/html/IBEDCPAY/storage/logs/scheduler.log')->everyMinute();

      #$schedule->command('monitor:sql-connections')->everyTenMinutes();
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
