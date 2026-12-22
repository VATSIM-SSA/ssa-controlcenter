<?php

namespace App\Services;

use App\Helpers\VatsimRating;
use App\Models\VatssaRosterSnapshot;
use App\Models\VatssaTerminalAction;
use App\Models\VatssaTerminalQuery;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * VATSSA: the division list, saved every night, and what changed between two of them (periods: half months).
 *
 * A snapshot is read from the nightly division pull (vatssa_vatsim_members), so it costs no
 * VATSIM call. Where a leaver went comes from the same table: CC already checks each member
 * who drops off the list, a few a minute. A rating change with no Terminal log entry is
 * flagged, except a move to or from Inactive or Suspended, which VATSIM makes itself.
 */
class VatssaRosterChanges
{
    /** How far before a period a logged rating change or approved transfer still counts. */
    public const GRACE_DAYS = 14;

    public function take(): VatssaRosterSnapshot
    {
        // One snapshot at a time, so two runs for one pull cannot both insert (Sourcery, PR 75).
        $lock = Cache::lock('vatssa-roster-snapshot', 600);
        if (! $lock->get()) {
            throw new RuntimeException('Another snapshot is being taken.');
        }
        try {
            // The pull time and the list are read in one transaction, and the pull writes both in one, so the
            // snapshot never pairs one pull's time with another pull's list (Sourcery, PR 75).
            $running = VatssaDiscordState::get('vatsim_pull_running');
            if ($running && Carbon::parse($running)->gt(now()->subHours(2))) {
                throw new RuntimeException('The division pull is still running, so no snapshot was taken.');
            }

            return DB::transaction(function () {
                // MySQL's default already reads one version per transaction; PostgreSQL needs asking (Sourcery, PR 76).
                if (DB::getDriverName() === 'pgsql') {
                    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                }

                return $this->takeNow();
            });
        } finally {
            $lock->release();
        }
    }

    private function takeNow(): VatssaRosterSnapshot
    {
        $pulledAt = VatssaDiscordState::get('vatsim_pull_at');
        // Today's pull only: a snapshot of yesterday's list would be dated today (Sourcery, PR 74).
        if (! $pulledAt || ! Carbon::parse($pulledAt)->isToday()) {
            throw new RuntimeException('Today\'s division pull has not finished, so no snapshot was taken.');
        }
        // One snapshot per pull: a second run or a retry keeps the first (Sourcery, PR 74).
        if ($existing = VatssaRosterSnapshot::where('pulled_at', Carbon::parse($pulledAt))->first()) {
            return $existing;
        }

        $members = DB::table('vatssa_vatsim_members')->where('in_org', true)->whereNotNull('rating')->get(['cid', 'rating']);
        if ($members->isEmpty()) {
            throw new RuntimeException('The division list is empty, so no snapshot was taken.');
        }

        $snapshot = VatssaRosterSnapshot::create(['taken_at' => now(), 'pulled_at' => Carbon::parse($pulledAt), 'member_count' => $members->count()]);
        foreach ($members->chunk(500) as $chunk) {
            DB::table('vatssa_roster_snapshot_members')->insert($chunk->map(fn ($m) => [
                'snapshot_id' => $snapshot->id, 'cid' => (int) $m->cid, 'rating' => (int) $m->rating,
            ])->values()->all());
        }

        return $snapshot;
    }

    /**
     * What a snapshot is compared with. The list is saved every night (22 Dec), but periods stay half-monthly:
     * the first snapshot from the 1st or the 15th closes a period and compares with the first of the half before;
     * any later snapshot in the same half compares with that half's first, so the latest one shows "so far".
     */
    public function previous(VatssaRosterSnapshot $snapshot): ?VatssaRosterSnapshot
    {
        $halfStart = self::halfStart($snapshot->taken_at);
        $firstOfHalf = VatssaRosterSnapshot::where('taken_at', '>=', $halfStart)->where('taken_at', '<=', $snapshot->taken_at)
            ->orderBy('taken_at')->orderBy('id')->first();
        if ($firstOfHalf && $firstOfHalf->id !== $snapshot->id) {
            return $firstOfHalf;
        }
        $prevStart = $halfStart->day === 15 ? $halfStart->copy()->startOfMonth() : $halfStart->copy()->subMonthNoOverflow()->setDay(15);

        return VatssaRosterSnapshot::where('taken_at', '>=', $prevStart)->where('taken_at', '<', $halfStart)->orderBy('taken_at')->orderBy('id')->first()
            ?? VatssaRosterSnapshot::where('taken_at', '<', $snapshot->taken_at)->orderByDesc('taken_at')->first();
    }

    /** The start of the half month a moment falls in: the 1st or the 15th, at midnight. */
    public static function halfStart(Carbon $at): Carbon
    {
        return $at->day >= 15 ? $at->copy()->setDay(15)->startOfDay() : $at->copy()->startOfMonth();
    }

    /**
     * The snapshots that end a period, from a list in time order: the first of each half month, plus the latest
     * snapshot of all when it falls inside a half month (the "so far" period). A past year never gets one.
     *
     * @param  Collection<int, VatssaRosterSnapshot>  $snapshots
     * @return Collection<int, VatssaRosterSnapshot>
     */
    public static function periodEnds(Collection $snapshots, ?VatssaRosterSnapshot $latest = null): Collection
    {
        $ends = $snapshots->groupBy(fn (VatssaRosterSnapshot $s) => self::halfStart($s->taken_at)->toDateString())->map->first()->values();
        if ($latest && $snapshots->contains('id', $latest->id) && ! $ends->contains('id', $latest->id)) {
            $ends->push($latest);
        }

        return $ends;
    }

    /** Whether a snapshot is the latest of all and closes no half month: its period runs "so far". */
    public static function isSoFar(VatssaRosterSnapshot $snapshot, ?VatssaRosterSnapshot $latest): bool
    {
        return $latest !== null && $snapshot->id === $latest->id
            && VatssaRosterSnapshot::where('taken_at', '>=', self::halfStart($snapshot->taken_at))->where('taken_at', '<', $snapshot->taken_at)->exists();
    }

    /**
     * @return array{
     *     joined: Collection<int, array{cid: int, rating: string, transfer_from: string|null}>,
     *     left: Collection<int, array{cid: int, rating: string, went_to: string}>,
     *     ratings: Collection<int, array{cid: int, from: string, to: string, logged: bool, flagged: bool}>
     * }
     */
    public function between(VatssaRosterSnapshot $before, VatssaRosterSnapshot $after): array
    {
        $old = $this->members($before);
        $new = $this->members($after);
        $since = $before->taken_at->copy()->subDays(self::GRACE_DAYS);
        $owner = (string) config('app.owner_code');

        $joinedCids = $new->keys()->diff($old->keys())->values();
        $transfers = $this->inChunks($joinedCids, fn ($chunk) => VatssaTerminalQuery::whereIn('cid', $chunk)->where('reason', 'transfer_in')
            ->where('decision', 'approved')->whereBetween('opened_at', [$since, $after->taken_at])->get(['cid', 'previous_division']))
            ->keyBy('cid');
        $joined = $joinedCids->map(fn ($cid) => [
            'cid' => (int) $cid, 'rating' => $this->ratingName($new[$cid]), 'transfer_from' => ($from = $transfers->get($cid)?->previous_division) === null ? null : (string) $from,
        ])->values();

        $leftCids = $old->keys()->diff($new->keys())->values();
        $facts = $this->inChunks($leftCids, fn ($chunk) => DB::table('vatssa_vatsim_members')->whereIn('cid', $chunk)->get(['cid', 'division', 'needs_lookup', 'in_org']))->keyBy('cid');
        $left = $leftCids->map(function ($cid) use ($old, $facts, $owner) {
            $fact = $facts->get($cid);
            $wentTo = match (true) {
                $fact === null => 'Unknown',
                (bool) $fact->needs_lookup => 'Waiting for a VATSIM check',
                $fact->division === null => 'No longer on VATSIM',
                $fact->division === $owner => (bool) $fact->in_org ? 'Back in SSA' : 'Still SSA by VATSIM, not on the list',
                default => (string) $fact->division,
            };

            return ['cid' => (int) $cid, 'rating' => $this->ratingName($old[$cid]), 'went_to' => $wentTo];
        })->values();

        $changed = $new->filter(fn ($rating, $cid) => $old->has($cid) && $old[$cid] !== $rating);
        $logged = $this->inChunks($changed->keys(), fn ($chunk) => VatssaTerminalAction::query()->where('type', 'rating_change')
            ->whereHas('terminalQuery', fn ($q) => $q->whereIn('cid', $chunk)->whereBetween('opened_at', [$since, $after->taken_at]))
            ->with('terminalQuery:id,cid')->get())
            ->map(fn ($action) => $action->terminalQuery->cid . ':' . $action->to_value)->flip();
        $quiet = [VatsimRating::INA->value, VatsimRating::SUS->value];
        $ratings = $changed->map(function ($rating, $cid) use ($old, $logged, $quiet) {
            $isLogged = $logged->has($cid . ':' . $this->ratingName($rating));
            $vatsimOwn = in_array($rating, $quiet, true) || in_array($old[$cid], $quiet, true);

            return [
                'cid' => (int) $cid, 'from' => $this->ratingName($old[$cid]), 'to' => $this->ratingName($rating),
                'logged' => $isLogged, 'flagged' => ! $isLogged && ! $vatsimOwn,
            ];
        })->values();

        return ['joined' => $joined, 'left' => $left, 'ratings' => $ratings];
    }

    /**
     * @return Collection<int, int> cid => rating
     */
    private function members(VatssaRosterSnapshot $snapshot): Collection
    {
        return DB::table('vatssa_roster_snapshot_members')->where('snapshot_id', $snapshot->id)->pluck('rating', 'cid')
            ->mapWithKeys(fn ($rating, $cid) => [(int) $cid => (int) $rating]);
    }

    /**
     * @param  Collection<int, mixed>  $ids
     */
    private function inChunks(Collection $ids, callable $fetch): Collection
    {
        $out = collect();
        foreach ($ids->chunk(500) as $chunk) {
            $out = $out->merge($fetch($chunk->values()->all()));
        }

        return $out;
    }

    private function ratingName(int $rating): string
    {
        return VatsimRating::tryFrom($rating)?->name ?? (string) $rating;
    }
}
