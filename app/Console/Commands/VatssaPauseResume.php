<?php

namespace App\Console\Commands;

use App\Services\VatssaPause;
use Illuminate\Console\Command;

class VatssaPauseResume extends Command
{
    protected $signature = 'vatssa:pause-resume';

    protected $description = 'Resume trainings whose leave of absence ends today';

    public function handle(VatssaPause $pause): int
    {
        $this->info('Resumed ' . $pause->resumeDue() . ' training(s).');

        return self::SUCCESS;
    }
}
