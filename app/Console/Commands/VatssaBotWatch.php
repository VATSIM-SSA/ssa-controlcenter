<?php

namespace App\Console\Commands;

use App\Services\VatssaDiscordState;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * VATSSA: tell tech when the Discord bot stops calling CC (Daniël, 22 Dec). The bot claims its queue every few
 * seconds, so `bot_seen_at` is fresh while it runs. When it goes quiet the bot cannot post the alert itself, so
 * CC sends it: an email to the tech address and, when set, a Discord webhook. Once when it goes quiet, once when
 * it is back. Runs every minute.
 */
class VatssaBotWatch extends Command
{
    /** Minutes without a call before the bot counts as offline. */
    public const QUIET_MINUTES = 10;

    protected $signature = 'vatssa:bot-watch';

    protected $description = 'Alert tech by email and webhook when the Discord bot stops calling CC, and when it is back';

    public function handle(): int
    {
        $seen = VatssaDiscordState::get('bot_seen_at');
        if (! $seen) {
            return self::SUCCESS; // never heard from it yet: nothing to compare
        }
        $seen = Carbon::parse($seen);
        $alerted = VatssaDiscordState::get('bot_offline_alerted_at');

        if (! $alerted && $seen->lt(now()->subMinutes(self::QUIET_MINUTES))) {
            $this->tell('VATSSA Discord bot offline', 'The Discord bot has not called Control Center since ' . $seen->utc()->format('j M Y H:i')
                . ' UTC (' . self::QUIET_MINUTES . ' minutes or more). Role sync, lookups and staff alerts are not running. Check the container on the VPS.');
            VatssaDiscordState::put('bot_offline_alerted_at', now()->toIso8601String());
        } elseif ($alerted && $seen->gt(Carbon::parse($alerted))) {
            $this->tell('VATSSA Discord bot back online', 'The Discord bot is calling Control Center again (last call ' . $seen->utc()->format('j M Y H:i')
                . ' UTC). It was reported offline at ' . Carbon::parse($alerted)->utc()->format('j M Y H:i') . ' UTC.');
            VatssaDiscordState::put('bot_offline_alerted_at', null);
        }

        return self::SUCCESS;
    }

    /** Email and webhook, each on its own: one failing never stops the other. */
    private function tell(string $subject, string $text): void
    {
        $this->info($text);
        if ($email = config('vatssa.tech_alert_email')) {
            try {
                Mail::raw($text, fn ($m) => $m->to($email)->subject($subject));
            } catch (Throwable $e) {
                report($e);
            }
        }
        if ($webhook = config('vatssa.tech_alert_webhook')) {
            try {
                Http::timeout(10)->post($webhook, ['content' => '**' . $subject . '**' . "\n" . $text, 'allowed_mentions' => ['parse' => []]]);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
