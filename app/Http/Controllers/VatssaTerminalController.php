<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\VatssaTerminalQuery;
use App\Services\VatssaMessageTemplates;
use App\Services\VatssaTerminal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * VATSSA: the Terminal log. See VatssaTerminal for the rules. View: vatssa.terminal.view;
 * logging: vatssa.terminal.log.
 */
class VatssaTerminalController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('vatssa.terminal.view');

        $filters = $request->validate([
            'cid' => 'nullable|string|max:60',
            'reason' => 'nullable|in:' . implode(',', array_keys(VatssaTerminal::REASONS)),
            'opened_by' => 'nullable|integer',
            'year' => 'nullable|integer|between:2000,2100',
        ]);

        $queries = VatssaTerminalQuery::with(['actions', 'opener'])
            // Part of a CID or a name is enough: "15" finds every CID with 15 in it.
            ->when(trim((string) ($filters['cid'] ?? '')), function ($q, $term) {
                $like = '%' . addcslashes($term, '%_\\') . '%';
                $q->where(fn ($w) => $w->whereRaw('CAST(cid AS CHAR) LIKE ?', [$like])->orWhere('member_name', 'like', $like));
            })
            ->when($filters['reason'] ?? null, fn ($q, $reason) => $q->where('reason', $reason))
            ->when($filters['opened_by'] ?? null, fn ($q, $by) => $q->where('opened_by', $by))
            ->when($filters['year'] ?? null, fn ($q, $year) => $q->whereBetween('opened_at', ["{$year}-01-01 00:00:00", "{$year}-12-31 23:59:59"]))
            ->orderByDesc('opened_at')->orderByDesc('id')
            ->paginate(50)->withQueryString();

        return view('vatssa.terminal.index', [
            'queries' => $queries,
            'filters' => $filters,
            'openers' => User::whereIn('id', VatssaTerminalQuery::query()->distinct()->pluck('opened_by'))->orderBy('first_name')->get(['id', 'first_name', 'last_name']),
            'firstYear' => (int) substr((string) (VatssaTerminalQuery::query()->min('opened_at') ?? now()), 0, 4),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('vatssa.terminal.log');

        $cid = (int) $request->query('cid') ?: null;

        return view('vatssa.terminal.create', [
            'cid' => $cid,
            'memberName' => $cid ? User::find($cid)?->name : null,
            'reason' => array_key_exists((string) $request->query('reason'), VatssaTerminal::REASONS) ? $request->query('reason') : null,
            'ratings' => VatssaTerminal::ratings(),
            'owner' => config('app.owner_code'),
        ]);
    }

    public function store(Request $request, VatssaTerminal $terminal, VatssaMessageTemplates $templates): RedirectResponse
    {
        Gate::authorize('vatssa.terminal.log');

        $result = $terminal->store($request->all(), Auth::user());
        $query = $result['query'];

        $message = "Logged: profile {$query->cid} opened for " . strtolower(VatssaTerminal::REASONS[$query->reason]) . '.';
        if ($result['email'] !== null) {
            $message .= $terminal->sendOutcome($query, $result['email'], $templates)
                ? ' The outcome email was sent.'
                : ' The outcome email could NOT be sent: reply to the member by hand.';
        }

        return redirect()->route('vatssa.terminal.show', $query)->withSuccess($message);
    }

    public function show(VatssaTerminalQuery $terminalQuery): View
    {
        Gate::authorize('vatssa.terminal.view');

        $query = $terminalQuery;
        $query->load(['actions.comment', 'opener']);

        return view('vatssa.terminal.show', [
            'query' => $query,
            'history' => VatssaTerminalQuery::with('actions')->where('cid', $query->cid)->whereKeyNot($query->id)->orderByDesc('opened_at')->get(),
            'requesters' => User::whereIn('id', $query->actions->pluck('requested_by')->filter())->get()->keyBy('id'),
        ]);
    }

    /**
     * The terminal comment for what the form says so far. The form asks for it when it reaches
     * the last step, so the wording lives in one place (VatssaTerminal::draftComment).
     */
    public function draftComment(Request $request): JsonResponse
    {
        Gate::authorize('vatssa.terminal.log');

        return response()->json(['text' => VatssaTerminal::draftComment($request->all())]);
    }
}
