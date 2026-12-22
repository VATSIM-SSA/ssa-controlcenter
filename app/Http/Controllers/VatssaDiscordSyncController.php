<?php

namespace App\Http\Controllers;

use App\Helpers\LogName;
use App\Jobs\VatssaTheoryJob;
use App\Models\User;
use App\Services\ActivityLogService;
use App\Services\VatssaControlAuthorisation;
use App\Services\VatssaDiscordRules;
use App\Services\VatssaDiscordState;
use App\Services\VatssaVatsimFacts;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * VATSSA: the Discord role sync, CC side.
 *
 * CC never calls the bot. CC queues a member; the bot claims rows with a lease, syncs,
 * and reports each result. A crashed bot's lease runs out and the row comes back. The
 * bot also reports who is in the server, which feeds the members table and its history.
 */
class VatssaDiscordSyncController extends Controller
{
    private const QUEUE = 'vatssa_discord_queue';

    private const MEMBERS = 'vatssa_discord_members';

    private const HISTORY = 'vatssa_discord_member_history';

    private const BOT_STATUS = 'bot_status';

    public const BOT_APPROVE = 'bot_approve';

    /**
     * Why a member can be queued. Interpolated into SQL by queue(), so only these are allowed.
     */
    private const REASONS = ['button', 'login', 'profile', 'change', 'join', 'daily', 'rule'];

    /**
     * An automatic request is queued from inside a save, before that request has
     * attached the endorsement's ratings, areas or positions. It waits this long, so
     * the bot never reads half-written data.
     */
    public const AUTO_SETTLE_SECONDS = 5;

    public const LEASE_SECONDS = 120;

    public const MAX_ATTEMPTS = 5;

    /**
     * CC's pseudonymised users carry this address (UserDelete).
     */
    public const PSEUDONYMISED_EMAIL = 'void@void.void';

    /**
     * Every status the bot may report, with the words the profile shows.
     */
    public const STATUSES = [
        'done' => 'Done',
        'partial' => 'Partly done',
        'no_change' => 'No change needed',
        'failed' => 'Failed',
        'unknown' => 'No answer from VATSIM',
        'not_on_discord' => 'Not on Discord',
        'paused' => 'Paused by a safety limit',
        'report' => 'Report mode, nothing applied',
    ];

    public const EVENTS = [
        'joined' => 'Joined the server',
        'left' => 'Left the server',
        'linked' => 'Linked to CID',
        'unlinked' => 'Unlinked from CID',
        'relinked' => 'Linked to another CID',
        'roles_changed' => 'Roles changed',
    ];

    public function store(User $user): RedirectResponse
    {
        $this->authorize('vatssaDiscordSync', $user);
        if ($user->email === self::PSEUDONYMISED_EMAIL) {
            return redirect()->route('user.show', $user->id)->withErrors('This member has been erased, so there is nothing to sync.');
        }

        self::queue([$user->id], 'button', Auth::id(), 0, true);
        VatssaVatsimFacts::refresh($user->id);
        ActivityLogService::info(LogName::Role, 'Discord role sync requested for ' . $user->id);

        return redirect()->route('user.show', $user->id)
            ->withSuccess('Discord role sync requested. If ' . $user->first_name . ' is on Discord, their roles update within a minute.');
    }

    /**
     * Put members in the queue. Atomic per row, so a change that lands while the bot is
     * working on the member is never lost: `generation` moves and the row goes round again.
     * MySQL applies these assignments left to right, so `fresh` must read `state` first.
     *
     * @param  array<int, int>  $userIds
     */
    public static function queue(array $userIds, string $reason, ?int $by = null, int $settle = 0, bool $fresh = false): void
    {
        abort_unless(in_array($reason, self::REASONS, true), 500, 'Unknown queue reason.');
        $now = now();
        $table = self::QUEUE;
        $wantsFresh = (int) $fresh;
        $low = in_array($reason, ['daily', 'rule'], true) ? 1 : 0;

        foreach (array_chunk($userIds, 500) as $ids) {
            // An erased person never goes back in, whichever path asked.
            $erased = DB::table('users')->whereIn('id', $ids)->where('email', self::PSEUDONYMISED_EMAIL)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $rows = array_map(fn (int $id) => [
                'user_id' => $id, 'reason' => $reason, 'requested_by' => $by, 'fresh' => $wantsFresh, 'state' => 'pending',
                'generation' => 1, 'attempts' => 0, 'available_at' => $now->copy()->addSeconds($settle), 'queued_at' => $now,
            ], array_values(array_diff($ids, $erased)));
            if (! $rows) {
                continue;
            }

            // While a row is waiting, a button stays a button and a bulk round never demotes it.
            DB::table($table)->upsert($rows, ['user_id'], [
                'fresh' => DB::raw("CASE WHEN {$table}.state IN ('pending', 'leased') AND {$table}.fresh = 1 THEN 1 ELSE {$wantsFresh} END"),
                'reason' => DB::raw("CASE WHEN {$table}.state IN ('pending', 'leased') AND ({$table}.reason = 'button' OR ({$low} = 1 AND {$table}.reason NOT IN ('daily', 'rule'))) THEN {$table}.reason ELSE '{$reason}' END"),
                'state' => DB::raw("CASE WHEN {$table}.state = 'leased' THEN 'leased' ELSE 'pending' END"),
                'generation' => DB::raw("{$table}.generation + 1"),
                'attempts' => DB::raw('0'),
                'requested_by', 'available_at', 'queued_at',
            ]);
        }
    }

    /**
     * Queue a member from a save, a login or a page view. Never throws: a failure here
     * must not break whatever triggered it, and the bot's sweep covers the member anyway.
     */
    public static function queueAuto(?int $userId, string $reason = 'change', bool $fresh = false): void
    {
        if (! $userId) {
            return;
        }
        try {
            // After commit: inside a caller's transaction a swallowed deadlock would leave that
            // transaction rolled back while the caller carried on as if it had saved.
            DB::afterCommit(function () use ($userId, $reason, $fresh) {
                try {
                    self::queue([$userId], $reason, null, $reason === 'change' ? self::AUTO_SETTLE_SECONDS : 0, $fresh);
                } catch (\Throwable $e) {
                    report($e);
                }
            });
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Staff opened a profile: at most once a minute per member, and never over a
     * request that is still waiting.
     */
    public static function queueOnView(int $userId): void
    {
        try {
            $row = DB::table(self::QUEUE)->where('user_id', $userId)->first();
            if ($row && ($row->state !== 'idle' || Carbon::parse($row->queued_at)->gt(now()->subMinute()))) {
                return;
            }
        } catch (\Throwable $e) {
            report($e);

            return;
        }
        self::queueAuto($userId, 'profile');
    }

    /**
     * A member was deleted or pseudonymised: drop their queue row, Discord link and
     * history. members() refuses to link them again. Never throws.
     */
    public static function forgetUser(int $userId): void
    {
        try {
            $accounts = DB::table(self::MEMBERS)->where('user_id', $userId)->orWhere('vatsim_cid', $userId)->pluck('discord_id');
            DB::table(self::QUEUE)->where('user_id', $userId)->delete();
            DB::table(self::HISTORY)->where('user_id', $userId)->orWhereIn('discord_id', $accounts)
                ->orWhere('detail', 'like', "CID {$userId} to %")->delete();
            DB::table(self::MEMBERS)->whereIn('discord_id', $accounts)->delete();
            VatssaVatsimFacts::forget($userId);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Bot API: lease the next rows. The daily round goes last, so it never delays a button.
     */
    public function claim(Request $request): JsonResponse
    {
        $input = $request->validate([
            'limit' => 'sometimes|integer|min:1|max:50',
            'status' => 'sometimes|array',
            'status.mode' => 'required_with:status|in:report,adds,live',
            'status.paused_removals' => 'required_with:status|boolean',
            'status.paused_adds' => 'required_with:status|boolean',
            'status.frozen' => 'required_with:status|integer|min:0',
        ]);
        $limit = (int) ($input['limit'] ?? 20);
        $now = now();
        // The bot's heartbeat for vatssa:bot-watch: written at most once a minute (it claims every few seconds).
        $seen = VatssaDiscordState::get('bot_seen_at');
        if (! $seen || Carbon::parse($seen)->lt($now->copy()->subMinute())) {
            VatssaDiscordState::put('bot_seen_at', $now->toIso8601String());
        }
        if (isset($input['status'])) {
            VatssaDiscordState::put(self::BOT_STATUS, [...$input['status'], 'seen_at' => $now->toIso8601String()]);
        }

        $claimed = DB::transaction(function () use ($limit, $now) {
            $rows = DB::table(self::QUEUE)
                ->where(fn ($q) => $q->where(fn ($p) => $p->where('state', 'pending')->where('available_at', '<=', $now))
                    ->orWhere(fn ($l) => $l->where('state', 'leased')->where('lease_until', '<', $now)))
                ->orderByRaw("reason IN ('daily', 'rule')")->orderBy('available_at')->limit($limit)->lockForUpdate()->get();

            $out = [];
            // Long enough for the bot to work through the whole batch.
            $lease = self::LEASE_SECONDS + 15 * $rows->count();
            foreach ($rows as $row) {
                $where = DB::table(self::QUEUE)->where('user_id', $row->user_id);
                if ($row->attempts >= self::MAX_ATTEMPTS) {
                    $where->update(['state' => 'idle', 'lease_until' => null, 'result' => 'failed',
                        'detail' => 'The bot took this ' . self::MAX_ATTEMPTS . ' times without answering.', 'finished_at' => $now]);

                    continue;
                }
                $where->update(['state' => 'leased', 'lease_until' => $now->copy()->addSeconds($lease), 'attempts' => $row->attempts + 1]);
                $out[] = ['cid' => (int) $row->user_id, 'generation' => (int) $row->generation, 'fresh' => (bool) $row->fresh, 'reason' => $row->reason];
            }

            return $out;
        }, 3);

        // Accounts with no CID have no queue row. Sent once; the sweep is the safety net.
        $accounts = DB::transaction(function () use ($limit) {
            $ids = DB::table(self::MEMBERS)->where('needs_sync', true)->where('in_server', true)
                ->orderBy('discord_id')->limit($limit)->lockForUpdate()->pluck('discord_id')->map(fn ($id) => (string) $id)->all();
            DB::table(self::MEMBERS)->whereIn('discord_id', $ids)->update(['needs_sync' => false]);

            return $ids;
        }, 3); // a member list can hold the same rows, and MySQL may pick this one to retry

        // An approval expires, so a bot that was offline cannot act on an old one.
        $approval = VatssaDiscordState::pull(self::BOT_APPROVE);

        return response()->json(['data' => $claimed, 'accounts' => $accounts, 'approve' => (bool) $approval && $approval['until'] > now()->timestamp]);
    }

    /**
     * Bot API: how a claimed row ended. If the member changed meanwhile, the row goes
     * round again. A repeat of an answer already recorded changes nothing.
     */
    public function result(Request $request, int $cid): Response
    {
        $data = $request->validate([
            'generation' => 'required|integer|min:1',
            'status' => 'required|string|in:' . implode(',', array_keys(self::STATUSES)),
            'detail' => 'nullable|string|max:500',
        ]);

        DB::transaction(function () use ($cid, $data) {
            $row = DB::table(self::QUEUE)->where('user_id', $cid)->lockForUpdate()->first();
            abort_unless($row, 404);
            if ($row->state !== 'leased') {
                return;
            }

            $now = now();
            $current = (int) $row->generation === (int) $data['generation'];
            DB::table(self::QUEUE)->where('user_id', $cid)->update([
                'state' => $current ? 'idle' : 'pending', 'lease_until' => null, 'attempts' => 0, 'fresh' => $current ? false : $row->fresh,
                'result' => $data['status'], 'detail' => $data['detail'] ?? null, 'finished_at' => $now,
            ]);

            if (in_array($data['status'], ['done', 'partial', 'no_change'], true)) {
                $account = DB::table(self::MEMBERS)->where('user_id', $cid)->first();
                if ($account) {
                    DB::table(self::MEMBERS)->where('discord_id', $account->discord_id)->update(['last_synced_at' => $now]);
                    if ($data['status'] !== 'no_change') {
                        DB::table(self::HISTORY)->insert(['discord_id' => $account->discord_id, 'user_id' => $cid, 'event' => 'roles_changed',
                            'detail' => Str::limit($data['detail'] ?? '', 250), 'created_at' => $now]);
                    }
                }
            }
        });

        return response()->noContent();
    }

    /**
     * Bot API: who is in the Discord server.
     *
     * complete = true (a sweep): anyone not listed has left. complete = false (a join, a
     * leave, a button): only the rows sent change. `at` is when the bot started building
     * the list; an older complete list than the last one applied is refused. An empty
     * complete list is refused too: far likelier a bot fault than a fact.
     *
     * cid: a number is the link, 0 is "VATSIM says not linked", null is "no answer", which
     * keeps what we had. user_id links a CC user who is neither deleted nor pseudonymised.
     * vatsim_cid is VATSIM's answer, also for people with no CC account, and is never kept
     * for a pseudonymised member. A CID sent for two accounts changes nothing for either.
     */
    public function members(Request $request): Response
    {
        $data = $request->validate([
            'complete' => 'required|boolean',
            'at' => 'required|numeric|min:0|max:' . (now()->timestamp + 300),
            'members' => 'present|array|max:50000',
            'members.*.discord_id' => ['required', 'string', 'regex:/^\d{15,21}$/'],
            'members.*.cid' => 'present|nullable|integer|min:0',
            'members.*.name' => 'nullable|string|max:100',
            'members.*.bot' => 'sometimes|boolean',
            'members.*.joined_at' => 'nullable|numeric|min:0|max:' . (now()->timestamp + 300),
            'members.*.roles' => 'sometimes|array|max:300',
            'members.*.roles.*' => ['string', 'regex:/^\d{15,21}$/'],
            'left' => 'sometimes|array|max:50000',
            'left.*' => ['string', 'regex:/^\d{15,21}$/'],
        ]);

        abort_if($data['complete'] && empty($data['members']), 422, 'A complete list cannot be empty.');

        $generatedAt = (float) $data['at'];
        if ($data['complete'] && $generatedAt < (float) VatssaDiscordState::get('presence_generation', 0)) {
            abort(409, 'An older list than the one already applied.');
        }

        // PHP turns these array keys into integers. Always cast back before a query: MySQL
        // compares an integer with a string column as a float, which matches neighbouring IDs.
        $sent = collect($data['members'])->keyBy('discord_id');

        $toQueue = [];
        $leftUsers = []; // VATSSA theory stage: members who left close their training
        DB::transaction(function () use ($data, $sent, $generatedAt, &$toQueue, &$leftUsers) {
            $toQueue = [];
            $leftUsers = [];
            $now = now();
            $existing = DB::table(self::MEMBERS)
                ->when(! $data['complete'], fn ($q) => $q->whereIn('discord_id', $sent->keys()->merge($data['left'] ?? [])->map(fn ($id) => (string) $id)))
                ->get()->keyBy('discord_id');
            $history = [];
            $log = function (string $id, ?int $cid, string $event, ?string $detail = null, $at = null) use (&$history, $now) {
                $history[] = ['discord_id' => $id, 'user_id' => $cid, 'event' => $event, 'detail' => $detail, 'created_at' => $at ?? $now];
            };

            // A sweep takes minutes. Someone who left after this list began stays left.
            if ($data['complete']) {
                $sent = $sent->reject(function (array $m, $id) use ($existing, $generatedAt) {
                    $old = $existing->get($id);

                    return $old && ! $old->in_server && $old->left_at && Carbon::parse($old->left_at)->timestamp >= $generatedAt;
                });
            }

            $counts = $sent->pluck('cid')->filter()->countBy();
            $known = User::whereIn('id', $counts->keys())->where(fn ($q) => $q->whereNull('email')->orWhere('email', '!=', self::PSEUDONYMISED_EMAIL))->pluck('id')->flip();
            $erased = User::whereIn('id', $counts->keys())->where('email', self::PSEUDONYMISED_EMAIL)->pluck('id')->flip();
            // CIDs VATSIM just confirmed for exactly one account outrank a link only being kept.
            $confirmed = $sent->filter(fn (array $m) => ($m['cid'] ?? 0) > 0 && $counts[$m['cid']] === 1 && $known->has($m['cid']))
                ->map(fn (array $m) => (int) $m['cid'])->values()->flip();

            // What each account should hold: [user_id, vatsim_linked]. Null cid or a clash keeps what we had.
            $targets = $sent->map(function (array $m, $id) use ($counts, $known, $existing, $confirmed) {
                $cid = $m['cid'];
                if ($cid === null || ($cid > 0 && $counts[$cid] > 1)) {
                    $old = $existing->get($id);
                    $kept = $old?->user_id ? (int) $old->user_id : null;

                    return [$kept !== null && $confirmed->has($kept) ? null : $kept, $old?->vatsim_linked];
                }

                return $cid === 0 ? [null, false] : [$known->has($cid) ? (int) $cid : null, true];
            });

            // One account per CID: whoever holds a CID that is moving lets go first.
            $moving = $targets->map(fn ($t) => $t[0])->filter();
            foreach (DB::table(self::MEMBERS)->whereIn('user_id', $moving->values())->get() as $holder) {
                if ($moving->get($holder->discord_id) !== (int) $holder->user_id) {
                    DB::table(self::MEMBERS)->where('discord_id', $holder->discord_id)->update(['user_id' => null]);
                    $log($holder->discord_id, (int) $holder->user_id, 'unlinked', 'CID moved to another Discord account');
                    if ($existing->has($holder->discord_id)) {
                        $existing[$holder->discord_id]->user_id = null;
                    }
                }
            }

            $rows = [];
            foreach ($sent as $id => $m) {
                $id = (string) $id; // see the note on $sent
                $old = $existing->get($id);
                [$user, $linked] = $targets[$id];
                $sentCid = $m['cid'] === null ? null : (int) $m['cid'];
                $vatsimCid = match (true) {
                    $sentCid === null, $sentCid > 0 && $counts[$sentCid] > 1 => $old?->vatsim_cid,
                    $sentCid === 0, $erased->has($sentCid) => null,
                    default => $sentCid,
                };
                $joined = isset($m['joined_at']) ? Carbon::createFromTimestamp((float) $m['joined_at']) : ($old->joined_at ?? null);

                if (! $old) {
                    $log($id, $user, 'joined', null, $joined);
                } elseif (! $old->in_server) {
                    $log($id, $user, 'joined');
                }
                $was = $old?->user_id ? (int) $old->user_id : null;

                // The join flow: the bot sends the CID, CC queues the member, the bot applies.
                // A sweep has just applied everyone, so only a partial list queues.
                $arrived = ! $old || ! $old->in_server || $user !== $was;
                $unlinkedArrival = false;
                if (! $data['complete'] && $arrived && empty($m['bot'])) {
                    if (($m['cid'] ?? null) > 0) {
                        $toQueue[] = (int) $m['cid'];
                    } elseif (($m['cid'] ?? null) === 0) {
                        $unlinkedArrival = true;
                    }
                }

                if ($user !== $was) {
                    if ($was && $user) {
                        $log($id, $user, 'relinked', "Now CID {$user}"); // never the old CID: it is someone else's
                    } elseif ($was) {
                        $log($id, $was, 'unlinked');
                    } else {
                        $log($id, $user, 'linked', "CID {$user}");
                    }
                }

                $rows[] = [
                    'discord_id' => $id, 'user_id' => $user, 'vatsim_cid' => $vatsimCid, 'vatsim_linked' => $linked, 'name' => $m['name'] ?? $old?->name,
                    'is_bot' => (bool) ($m['bot'] ?? $old?->is_bot ?? false), 'in_server' => true, 'joined_at' => $joined,
                    'left_at' => null, 'last_synced_at' => $old?->last_synced_at, 'last_seen_at' => $now,
                    'role_ids' => array_key_exists('roles', $m) ? json_encode(array_values($m['roles'])) : ($old?->role_ids),
                    'needs_sync' => $unlinkedArrival || (bool) ($old?->needs_sync),
                ];
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table(self::MEMBERS)->upsert($chunk, ['discord_id'], ['user_id', 'vatsim_cid', 'vatsim_linked', 'name', 'is_bot', 'in_server', 'joined_at', 'left_at', 'last_seen_at', 'role_ids', 'needs_sync']);
            }

            $gone = $data['complete']
                ? $existing->keys()->diff($sent->keys())
                : collect($data['left'] ?? [])->diff($sent->keys());
            foreach ($gone as $id) {
                $id = (string) $id;
                $row = $existing->get($id);
                // Someone seen after this list began joined while it was being built: not gone.
                if ($row && $row->in_server && (! $data['complete'] || Carbon::parse($row->last_seen_at)->timestamp < $generatedAt)) {
                    // Re-checked in the write: a join can commit after this list read the row.
                    $left = DB::table(self::MEMBERS)->where('discord_id', $id)
                        ->when($data['complete'], fn ($q) => $q->where('last_seen_at', '<', Carbon::createFromTimestamp((int) ceil($generatedAt))))
                        ->update(['in_server' => false, 'left_at' => $now]);
                    if ($left) {
                        $log($id, $row->user_id ? (int) $row->user_id : null, 'left');
                        if ($row->user_id) {
                            $leftUsers[] = (int) $row->user_id;
                        }
                    }
                }
            }
            foreach (array_chunk($history, 500) as $chunk) {
                DB::table(self::HISTORY)->insert($chunk);
            }
            if ($data['complete']) {
                self::releaseRetiredRoles($sent);
            }
        }, 3);

        if ($toQueue) {
            try {
                self::queue(array_values(array_unique($toQueue)), 'join');
            } catch (\Throwable $e) {
                // A retry would see them as already here, so hand them to the next claim instead.
                report($e);
                DB::table(self::MEMBERS)->whereIn('user_id', array_values(array_unique($toQueue)))->update(['needs_sync' => true]);
            }
        }

        foreach (array_unique($leftUsers) as $cid) {
            VatssaTheoryJob::dispatch('discord_left', $cid);
        }

        if ($data['complete']) {
            VatssaDiscordState::put('presence_at', now()->toIso8601String());
            VatssaDiscordState::put('presence_generation', $generatedAt);
        }

        return response()->noContent();
    }

    /**
     * A retired role is managed only until nobody has it. After that staff may hand it out again.
     *
     * @param  Collection<int, array<string, mixed>>  $members
     */
    private static function releaseRetiredRoles(Collection $members): void
    {
        $held = $members->flatMap(fn (array $m) => $m['roles'] ?? [])->map(fn ($id) => (string) $id)->unique();
        $free = DB::table('vatssa_discord_guild_roles')->where('retired', true)->pluck('discord_role_id')
            ->map(fn ($id) => (string) $id)->diff($held)->values();
        if ($free->isNotEmpty()) {
            DB::table('vatssa_discord_guild_roles')->whereIn('discord_role_id', $free)->update(['retired' => false]);
        }
    }

    /**
     * Bot API: the Discord roles each account should have. CC decides; the bot applies.
     * `unknown` accounts have no VATSIM answer yet and must be left as they are.
     */
    public function roles(Request $request, VatssaDiscordRules $rules): JsonResponse
    {
        $data = $request->validate([
            'accounts' => 'present|array|max:5000',
            'accounts.*.discord_id' => ['required', 'string', 'regex:/^\d{15,21}$/'],
            'accounts.*.cid' => 'required|integer|min:0',
        ]);

        $answer = $rules->evaluate($data['accounts']);

        return response()->json([
            'managed' => $rules->managed(),
            'roles' => (object) $answer['roles'],
            'unknown' => $answer['unknown'],
            'users_count' => User::count(),
            ...$answer['facts'],
        ]);
    }

    /**
     * Bot API: full names for the online ATC board. A CID left out has no usable name in CC.
     */
    public function controllerNames(Request $request): JsonResponse
    {
        /** @var array{cids: list<int>} $data */
        $data = $request->validate([
            'cids' => 'present|array|max:200',
            'cids.*' => 'required|integer|min:1',
        ]);

        $names = User::whereIn('id', $data['cids'])
            ->where(fn ($q) => $q->whereNull('email')->orWhere('email', '!=', self::PSEUDONYMISED_EMAIL))
            ->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn (User $u) => [$u->id => trim($u->first_name . ' ' . $u->last_name)])
            ->filter();

        return response()->json(['names' => (object) $names->all()]);
    }

    /**
     * Bot API: which online controllers may not be on their position, and why.
     */
    public function controllerAuthorisation(Request $request, VatssaControlAuthorisation $check): JsonResponse
    {
        /** @var array{controllers: list<array{callsign: string, cid: int, type: string}>} $data */
        $data = $request->validate([
            'controllers' => 'present|array|max:200',
            'controllers.*.callsign' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9_-]+$/'],
            'controllers.*.cid' => 'required|integer|min:1',
            'controllers.*.type' => 'required|in:DEL,GND,TWR,APP,CTR,FSS',
        ]);

        $users = User::with(['endorsements.ratings', 'endorsements.positions', 'trainings', 'atcActivity'])
            ->whereIn('id', array_column($data['controllers'], 'cid'))
            ->where(fn ($q) => $q->whereNull('email')->orWhere('email', '!=', self::PSEUDONYMISED_EMAIL))
            ->get()->keyBy('id');

        $problems = [];
        foreach ($data['controllers'] as $controller) {
            if ($why = $check->problem($users->get((int) $controller['cid']), $controller['type'], $controller['callsign'])) {
                $problems[$controller['callsign']] = $why;
            }
        }

        return response()->json(['problems' => (object) $problems]);
    }

    /**
     * Bot API: the server's roles, so the rule page shows names. An empty list is a fault.
     */
    public function guildRoles(Request $request): Response
    {
        $data = $request->validate([
            'roles' => 'required|array|min:1|max:300',
            'roles.*.id' => ['required', 'string', 'regex:/^\d{15,21}$/'],
            'roles.*.name' => 'required|string|max:100',
            'roles.*.colour' => 'required|integer|min:0',
            'roles.*.position' => 'required|integer',
            'roles.*.assignable' => 'required|boolean',
        ]);

        $now = now();
        $rows = array_map(fn ($r) => ['discord_role_id' => (string) $r['id'], 'name' => $r['name'], 'colour' => $r['colour'],
            'position' => $r['position'], 'assignable' => $r['assignable'], 'retired' => false, 'seen_at' => $now], $data['roles']);

        DB::transaction(function () use ($rows) {
            DB::table('vatssa_discord_guild_roles')->upsert($rows, ['discord_role_id'], ['name', 'colour', 'position', 'assignable', 'seen_at']);
            // Gone from Discord. A retired role goes too: there is nothing left to remove.
            DB::table('vatssa_discord_guild_roles')->whereNotIn('discord_role_id', array_column($rows, 'discord_role_id'))->delete();
        });

        return response()->noContent();
    }

    /**
     * Staff page: every Discord account the bot has seen. See App\Livewire\VatssaDiscordMembers.
     */
    public function index(Request $request): View
    {
        abort_unless($request->user()->hasPermission('vatssa.discord.members.view'), 403);

        return view('vatssa.discord.members');
    }

    /**
     * Discord role names, keyed 'r<id>' because PHP would turn a bare snowflake key into an int.
     */
    private static function roleNames(): Collection
    {
        return DB::table('vatssa_discord_guild_roles')->pluck('name', 'discord_role_id')->mapWithKeys(fn ($name, $id) => ['r' . $id => $name]);
    }

    /**
     * For the profile: the roles this account has, and what the rules still want changed.
     *
     * @return array{current: array<int, string>, add: array<int, string>, remove: array<int, string>}|null
     */
    public static function rolesFor(?object $account): ?array
    {
        if (! $account?->in_server || $account->role_ids === null || ! $account->user_id) {
            return null;
        }
        try {
            $rules = app(VatssaDiscordRules::class);
            $managed = $rules->managed();
            $have = array_map('strval', json_decode($account->role_ids, true) ?: []);
            $id = (string) $account->discord_id;
            $want = $rules->evaluate([['discord_id' => $id, 'cid' => (int) $account->user_id]])['roles'][$id] ?? null;
            $names = self::roleNames();
            $label = fn (array $ids) => array_values(array_map(fn ($role) => $names->get('r' . $role) ?? $role, $ids));

            return [
                'current' => $label(array_intersect($have, $managed)),
                'add' => $want === null ? [] : $label(array_diff($want, $have)),
                'remove' => $want === null ? [] : $label(array_diff(array_intersect($have, $managed), $want)),
            ];
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * What the bot last said about itself, for the rule page. Null if never heard from.
     *
     * @return array{mode: string, paused_removals: bool, paused_adds: bool, frozen: int, seen_at: string, online: bool}|null
     */
    public static function botStatus(): ?array
    {
        $status = VatssaDiscordState::get(self::BOT_STATUS);

        return $status ? [...$status, 'online' => Carbon::parse($status['seen_at'])->gt(now()->subMinutes(2))] : null;
    }

    /**
     * For the profile: the member's Discord account, its history, and when the bot last
     * sent a complete list. 'at' is null when it never has, or not in the last two hours:
     * then CC does not know, and says so.
     *
     * @return array{at: Carbon|null, account: object|null, history: Collection<int, object>}
     */
    public static function presenceFor(int $userId): array
    {
        $at = VatssaDiscordState::get('presence_at');
        $at = $at ? Carbon::parse($at) : null;

        return [
            'at' => $at && $at->gt(now()->subHours(2)) ? $at : null,
            'account' => DB::table(self::MEMBERS)->where('user_id', $userId)->first(),
            'history' => DB::table(self::HISTORY)->where('user_id', $userId)->orderByDesc('id')->limit(30)->get(),
        ];
    }

    /**
     * The member's queue row, for the profile panel. Null if never queued.
     */
    public static function latestFor(int $userId): ?object
    {
        return DB::table(self::QUEUE)->where('user_id', $userId)->first();
    }
}
