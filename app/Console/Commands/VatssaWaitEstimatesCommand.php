<?php

namespace App\Console\Commands;

use App\Services\VatssaWaitEstimates;
use Illuminate\Console\Command;

class VatssaWaitEstimatesCommand extends Command
{
    protected $signature = 'vatssa:wait-estimates';

    protected $description = 'Work out the average wait for a mentor per area and rating';

    public function handle(VatssaWaitEstimates $estimates): int
    {
        $this->info('Estimates for ' . $estimates->recompute() . ' area and rating pair(s).');

        return self::SUCCESS;
    }
}
