<?php

namespace App\Console\Commands;

use App\Engines\BookingRequestEngine;
use Illuminate\Console\Command;

class ProcessBookingRequests extends Command
{
    protected $signature = 'requests:process';

    protected $description = 'Closes booking requests that were not answered in time, and tells the owner about accepted ones that were not paid';

    public function handle(BookingRequestEngine $requests): int
    {
        ['expired' => $expired, 'overdue' => $overdue] = $requests->process();

        $this->info("{$expired} request(s) closed, {$overdue} unpaid reported.");

        return self::SUCCESS;
    }
}
