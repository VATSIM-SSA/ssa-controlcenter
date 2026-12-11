<?php

namespace App\Http\Controllers;

use App\Models\VatssaRosterSnapshot;
use App\Models\VatssaTerminalQuery;
use App\Services\VatssaRosterChanges;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * VATSSA: Terminal statistics. Joins, leaves and rating changes between roster snapshots,
 * and what the Terminal log holds. Same right as the log: vatssa.terminal.view.
 */
class VatssaTerminalStatsController extends Controller
{
    /** Periods shown on the overview. */
    private const PERIODS = 24;

    public function index(VatssaRosterChanges $changes): View
    {
        Gate::authorize('vatssa.terminal.view');

        $snapshots = VatssaRosterSnapshot::orderByDesc('taken_at')->limit(self::PERIODS + 1)->get();
        $periods = $snapshots->slice(0, self::PERIODS)->values()->map(function (VatssaRosterSnapshot $snapshot, int $i) use ($snapshots, $changes) {
            $before = $snapshots->get($i + 1);
            if (! $before) {
                return ['snapshot' => $snapshot, 'before' => null];
            }
            $diff = $changes->between($before, $snapshot);

            return [
                'snapshot' => $snapshot, 'before' => $before,
                'joined' => $diff['joined']->count(),
                'transfers' => $diff['joined']->whereNotNull('transfer_from')->count(),
                'left' => $diff['left']->count(),
                'ratings' => $diff['ratings']->count(),
                'flagged' => $diff['ratings']->where('flagged', true)->count(),
            ];
        });

        $byMonth = VatssaTerminalQuery::query()->get(['reason', 'opened_at'])
            ->groupBy(fn ($q) => $q->opened_at->format('Y-m'))
            ->map(fn ($rows) => $rows->countBy('reason'))
            ->sortKeysDesc()->take(24);

        $transfers = VatssaTerminalQuery::where('reason', 'transfer_in');

        return view('vatssa.terminal.stats', [
            'periods' => $periods,
            'byMonth' => $byMonth,
            'transferTotals' => (clone $transfers)->selectRaw('decision, count(*) as total')->groupBy('decision')->pluck('total', 'decision'),
            'transferFrom' => (clone $transfers)->where('decision', 'approved')->whereNotNull('previous_division')
                ->selectRaw('previous_division, count(*) as total')->groupBy('previous_division')->orderByDesc('total')->pluck('total', 'previous_division'),
            'denyReasons' => (clone $transfers)->where('decision', 'denied')->selectRaw('deny_reason, count(*) as total')->groupBy('deny_reason')->pluck('total', 'deny_reason'),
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
