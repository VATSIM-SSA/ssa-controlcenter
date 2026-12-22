<?php

namespace App\Http\Controllers;

use App\Models\VatssaRosterSnapshot;
use App\Models\VatssaTerminalAction;
use App\Models\VatssaTerminalQuery;
use App\Services\VatssaRosterChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * VATSSA: Membership statistics, per quarter of a year. Joins, leaves and rating changes come
 * from the division list (saved nightly, compared per half month); transfers, visits and rating upgrades from the
 * Terminal log. Same right as the log: vatssa.terminal.view.
 */
class VatssaTerminalStatsController extends Controller
{
    /** The ratings counted as upgrades, in table order. */
    private const UPGRADE_RATINGS = ['S1', 'S2', 'S3', 'C1', 'C3'];

    public function index(Request $request, VatssaRosterChanges $changes): View
    {
        Gate::authorize('vatssa.terminal.view');

        $first = VatssaTerminalQuery::query()->min('opened_at') ?? VatssaRosterSnapshot::query()->min('taken_at') ?? now();
        $firstYear = (int) substr((string) $first, 0, 4);
        $year = (int) $request->query('year', now()->year);
        $year = max($firstYear, min(now()->year, $year));
        $start = Carbon::create($year)->startOfYear();
        $end = $start->copy()->endOfYear();
        $quarterOf = fn (Carbon $date) => intdiv($date->month - 1, 3) + 1;
        $blank = [1 => 0, 2 => 0, 3 => 0, 4 => 0];

        // The division list: each period counts in the quarter its later snapshot was taken.
        $members = ['members' => [1 => null, 2 => null, 3 => null, 4 => null], 'joined' => $blank, 'transfers' => $blank, 'left' => $blank, 'ratings' => $blank, 'flagged' => $blank];
        // VATSIM's own changes: suspension and inactivity, and coming back from either. Never flagged.
        $status = ['Suspended' => $blank, 'Back from suspension' => $blank, 'Made inactive' => $blank, 'Back from inactive' => $blank];
        $snapshots = VatssaRosterSnapshot::whereBetween('taken_at', [$start, $end])->orderBy('taken_at')->get();
        $periods = collect();
        // Members at the end of each quarter: its latest snapshot, whatever the periods are (Sourcery, PR 74).
        foreach ($snapshots as $snapshot) {
            $members['members'][$quarterOf($snapshot->taken_at)] = $snapshot->member_count;
        }
        $latest = VatssaRosterSnapshot::orderByDesc('taken_at')->orderByDesc('id')->first();
        // Saved every night; compared per half month, plus a "so far" period to the latest of all (22 Dec).
        foreach (VatssaRosterChanges::periodEnds($snapshots, $latest) as $snapshot) {
            $q = $quarterOf($snapshot->taken_at);
            $before = $changes->previous($snapshot);
            if (! $before) {
                continue;
            }
            $diff = $changes->between($before, $snapshot);
            $quiet = fn (array $r) => in_array($r['from'], ['SUS', 'INA'], true) || in_array($r['to'], ['SUS', 'INA'], true);
            foreach ($diff['ratings']->filter($quiet) as $r) {
                $key = match (true) {
                    $r['to'] === 'SUS' => 'Suspended',
                    $r['to'] === 'INA' => 'Made inactive',
                    $r['from'] === 'SUS' => 'Back from suspension',
                    default => 'Back from inactive',
                };
                $status[$key][$q]++;
            }
            $row = [
                'joined' => $diff['joined']->count(),
                'transfers' => $diff['joined']->whereNotNull('transfer_from')->count(),
                'left' => $diff['left']->count(),
                'ratings' => $diff['ratings']->reject($quiet)->count(),
                'flagged' => $diff['ratings']->where('flagged', true)->count(),
                'status' => $diff['ratings']->filter($quiet)->count(),
            ];
            foreach ($row as $key => $count) {
                if (isset($members[$key])) {
                    $members[$key][$q] += $count;
                }
            }
            $periods->push(['snapshot' => $snapshot, 'before' => $before, 'soFar' => VatssaRosterChanges::isSoFar($snapshot, $latest)] + $row);
        }

        // Rating upgrades the Terminal log recorded, by the rating reached.
        $upgrades = array_fill_keys(self::UPGRADE_RATINGS, $blank);
        $actions = VatssaTerminalAction::query()->where('type', 'rating_change')->whereIn('to_value', self::UPGRADE_RATINGS)
            ->whereHas('terminalQuery', fn ($q) => $q->whereBetween('opened_at', [$start, $end]))
            ->with('terminalQuery:id,opened_at')->get(['id', 'query_id', 'from_value', 'to_value']);
        $order = array_flip(['OBS', 'S1', 'S2', 'S3', 'C1', 'C3']);
        foreach ($actions as $action) {
            if (isset($order[$action->from_value]) && $order[$action->from_value] < $order[$action->to_value]) {
                $upgrades[$action->to_value][$quarterOf($action->terminalQuery->opened_at)]++;
            }
        }

        // Requests handled through the terminal.
        $requests = [
            'Transfers accepted' => $blank, 'Transfers denied' => $blank,
            'Visits accepted' => $blank, 'Visits denied' => $blank,
            'Staff eligibility checks' => $blank, 'Opened in error' => $blank, 'Profiles opened' => $blank,
        ];
        $queries = VatssaTerminalQuery::whereBetween('opened_at', [$start, $end])->get(['reason', 'decision', 'opened_in_error', 'opened_at']);
        foreach ($queries as $query) {
            $q = $quarterOf($query->opened_at);
            $requests['Profiles opened'][$q]++;
            $key = match (true) {
                $query->reason === 'transfer_in' && $query->decision === 'approved' => 'Transfers accepted',
                $query->reason === 'transfer_in' && $query->decision === 'denied' => 'Transfers denied',
                $query->reason === 'visiting' && $query->decision === 'accepted' => 'Visits accepted',
                $query->reason === 'visiting' && $query->decision === 'not_accepted' => 'Visits denied',
                $query->reason === 'staff_check' => 'Staff eligibility checks',
                default => null,
            };
            if ($key) {
                $requests[$key][$q]++;
            }
            if ($query->opened_in_error) {
                $requests['Opened in error'][$q]++;
            }
        }

        $transfers = VatssaTerminalQuery::where('reason', 'transfer_in')->whereBetween('opened_at', [$start, $end]);

        return view('vatssa.terminal.stats', [
            'year' => $year,
            'firstYear' => $firstYear,
            'quarter' => $year === now()->year ? $quarterOf(now()) : 4,
            'latest' => VatssaRosterSnapshot::orderByDesc('taken_at')->first(),
            'members' => $members,
            'status' => $status,
            'upgrades' => $upgrades,
            'requests' => $requests,
            'periods' => $periods->reverse()->values(),
            'transferFrom' => (clone $transfers)->where('decision', 'approved')->whereNotNull('previous_division')
                ->selectRaw('previous_division, count(*) as total')->groupBy('previous_division')->orderByDesc('total')->pluck('total', 'previous_division'),
            'denyReasons' => (clone $transfers)->where('decision', 'denied')->selectRaw('deny_reason, count(*) as total')->groupBy('deny_reason')->orderByDesc('total')->pluck('total', 'deny_reason'),
        ]);
    }

    public function period(VatssaRosterSnapshot $snapshot, VatssaRosterChanges $changes): View
    {
        Gate::authorize('vatssa.terminal.view');

        $before = $changes->previous($snapshot);
        abort_unless($before, 404, 'This is the first snapshot: there is nothing to compare it with.');

        return view('vatssa.terminal.period', [
            'snapshot' => $snapshot,
            'before' => $before,
            ...$changes->between($before, $snapshot),
        ]);
    }
}
