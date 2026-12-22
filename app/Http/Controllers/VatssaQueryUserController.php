<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\VatssaTerminalQuery;
use App\Services\VatssaVatsimPublic;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * VATSSA: Query user. Any staff member (anyone holding a role) looks up a VATSIM ID and sees
 * its public VATSIM record, fetched live. Terminal Operators also see the Terminal log for it.
 */
class VatssaQueryUserController extends Controller
{
    public function show(Request $request, VatssaVatsimPublic $vatsim): View
    {
        Gate::authorize('vatssaQueryUser');

        $data = $request->validate(['cid' => 'nullable|integer|between:800000,99999999'], [
            'cid.*' => 'A VATSIM ID is a number of six to eight digits.',
        ]);
        $cid = isset($data['cid']) ? (int) $data['cid'] : null;

        $ccUser = $cid ? User::find($cid) : null;

        return view('vatssa.query-user', [
            'cid' => $cid,
            // The member's CC profile, when there is one the viewer may open (22 Dec).
            'ccUser' => $ccUser && Auth::user()->can('view', $ccUser) ? $ccUser : null,
            'result' => $cid ? $vatsim->lookup($cid) : null,
            'terminal' => $cid && Auth::user()->can('vatssa.terminal.view')
                ? VatssaTerminalQuery::with('actions')->where('cid', $cid)->orderByDesc('opened_at')->get()
                : null,
        ]);
    }
}
