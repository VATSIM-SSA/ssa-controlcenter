<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\VatssaTerminalAction;
use App\Models\VatssaTerminalComment;
use App\Models\VatssaTerminalQuery;
use App\Services\VatssaMessageTemplates;
use App\Services\VatssaTerminal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * VATSSA: the Terminal log. See VatssaTerminal for the rules. View: vatssa.terminal.view;
 * logging: vatssa.terminal.log; preset comments: vatssa.terminal.comments.manage.
 */
class VatssaTerminalController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('vatssa.terminal.view');

        $filters = $request->validate([
            'cid' => 'nullable|integer',
            'reason' => 'nullable|in:' . implode(',', array_keys(VatssaTerminal::REASONS)),
            'opened_by' => 'nullable|integer',
            'year' => 'nullable|integer|between:2000,2100',
        ]);

        $queries = VatssaTerminalQuery::with(['actions', 'opener'])
            ->when($filters['cid'] ?? null, fn ($q, $cid) => $q->where('cid', $cid))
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

        $comments = VatssaTerminalComment::where('active', true)->orderBy('code')->get();
        $active = $comments->pluck('code')->flip();
        $suggest = VatssaTerminal::SUGGESTED_COMMENTS;
        $suggest['rating'] = array_filter($suggest['rating'], fn ($code) => $active->has($code));
        foreach (['visiting', 'staff_check', 'transfer_denied_disciplinary', 'transfer_denied'] as $key) {
            $suggest[$key] = $active->has($suggest[$key]) ? $suggest[$key] : null;
        }

        return view('vatssa.terminal.create', [
            'suggest' => $suggest,
            'cid' => $cid,
            'memberName' => $cid ? User::find($cid)?->name : null,
            'reason' => array_key_exists((string) $request->query('reason'), VatssaTerminal::REASONS) ? $request->query('reason') : null,
            'comments' => $comments,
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

    public function comments(): View
    {
        Gate::authorize('vatssa.terminal.comments.manage');

        return view('vatssa.terminal.comments', [
            'comments' => VatssaTerminalComment::orderBy('code')->get(),
            'uses' => VatssaTerminalAction::query()->whereNotNull('comment_code')->selectRaw('comment_code, count(*) as total')->groupBy('comment_code')->pluck('total', 'comment_code'),
        ]);
    }

    /**
     * Add a preset comment or change one. A code never changes once made, so old entries keep
     * their meaning; a comment no longer used is retired, not deleted.
     */
    public function saveComment(Request $request): RedirectResponse
    {
        Gate::authorize('vatssa.terminal.comments.manage');

        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9-]+$/'],
            'label' => 'required|string|max:60',
            'text' => 'required|string|max:1000',
            'active' => 'boolean',
        ], ['code.regex' => 'Codes use capitals, digits and dashes, like SSA-VT-017.']);

        VatssaTerminalComment::updateOrCreate(['code' => $data['code']], [
            'label' => $data['label'],
            'text' => $data['text'],
            'active' => (bool) ($data['active'] ?? false),
            'updated_by' => Auth::id(),
        ]);

        return back()->withSuccess("Preset comment {$data['code']} saved.");
    }
}
