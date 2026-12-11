<?php

namespace App\Jobs;

use App\Models\Training;
use App\Services\VatssaTheoryFlow;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * VATSSA: one step of the theory flow, off the request. Actions: created, login, retry, reenrol, sync, discord_left.
 */
class VatssaTheoryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public string $action, public int $id) {}

    public function handle(VatssaTheoryFlow $flow): void
    {
        if ($this->action === 'login') {
            $flow->moodleLogin($this->id);

            return;
        }
        if ($this->action === 'discord_left') {
            $flow->discordLeft($this->id);

            return;
        }

        $training = Training::find($this->id);
        if (! $training) {
            return;
        }

        match ($this->action) {
            'created' => $flow->created($training),
            'retry' => $flow->retry($training),
            'reenrol' => $flow->reenrol($training),
            'sync' => $flow->syncNow($training),
            default => null,
        };
    }
}
