<?php

namespace App\Console\Commands;

use App\Services\VatssaRosterChanges;
use Illuminate\Console\Command;

// VATSSA: the division list as it stands today, for Terminal statistics. Scheduled every night (22 Dec; was the 1st and 15th).
class VatssaRosterSnapshot extends Command
{
    protected $signature = 'vatssa:roster-snapshot';

    protected $description = 'Save the division list for join, leave and rating statistics';

    public function handle(VatssaRosterChanges $changes): int
    {
        try {
            $snapshot = $changes->take();
        } catch (\Throwable $e) {
            report($e);
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("{$snapshot->member_count} members saved.");

        return self::SUCCESS;
    }
}
