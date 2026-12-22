<?php

namespace App\Http\Controllers;

use App\Models\Training;
use App\Models\VatssaNoShow;
use App\Services\VatssaNoShows;
use App\Services\VatssaPipelines;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * VATSSA: add or remove a no-show on a training (Daniël, 6 Dec). Staff who manage the training:
 * the area's Pipeline Coordinators, the ATC Training Manager and admins.
 */
class VatssaNoShowController extends Controller
{
    public function store(Request $request, Training $training, VatssaNoShows $noShows): RedirectResponse
    {
        $this->authorize('update', $training);
        if (! $training->status->isOpen()) {
            return back()->withErrors('The training is closed.');
        }
        if (! VatssaPipelines::inTraining($training)) {
            return back()->withErrors('A no-show can only be added in Active training or Awaiting exam.');
        }
        $data = $request->validate([
            'session_on' => 'required|date|before_or_equal:today|after:' . $training->created_at->copy()->subDay()->toDateString(),
            'note' => 'nullable|string|max:1000',
        ]);
        $noShows->add($training, Carbon::parse($data['session_on']), $data['note'] ?? null, Auth::user());

        return back()->withSuccess('No-show recorded: ' . VatssaNoShow::words(VatssaNoShow::countFor($training->id)) . ' on this training.');
    }

    public function destroy(Request $request, Training $training, VatssaNoShow $noShow, VatssaNoShows $noShows): RedirectResponse
    {
        $this->authorize('update', $training);
        abort_unless((int) $noShow->training_id === (int) $training->id && $noShow->removed_at === null, 404);
        $reason = $request->validate(['reason' => 'required|string|min:3|max:500'])['reason'];
        $noShows->remove($noShow, $reason, Auth::user());

        return back()->withSuccess('No-show removed: ' . VatssaNoShow::words(VatssaNoShow::countFor($training->id)) . ' on this training now.');
    }
}
