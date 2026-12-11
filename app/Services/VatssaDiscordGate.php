<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * VATSSA: is a member on the VATSSA Discord? From CC's own Discord data, reported by
 * the bot. "unknown" when the bot has not sent a complete list in the last two hours:
 * nothing is ever refused or closed on unknown.
 */
class VatssaDiscordGate
{
    public const IN = 'in';

    public const LEFT = 'left';

    public const NOT_ON = 'not_on';

    public const UNKNOWN = 'unknown';

    /**
     * In, left, not on, or unknown (the bot has not reported in the last two hours). Two small
     * reads: the presence time and the member row.
     */
    public function status(int $cid): string
    {
        // Same rule as VatssaDiscordSyncController::presenceFor: a report older than two hours is no report.
        $at = VatssaDiscordState::get('presence_at');
        if (! $at || Carbon::parse($at)->lte(now()->subHours(2))) {
            return self::UNKNOWN;
        }
        $account = DB::table('vatssa_discord_members')->where('user_id', $cid)->first();

        return ! $account ? self::NOT_ON : ($account->in_server ? self::IN : self::LEFT);
    }

    public function allows(int $cid): bool
    {
        return in_array($this->status($cid), [self::IN, self::UNKNOWN], true);
    }
}
