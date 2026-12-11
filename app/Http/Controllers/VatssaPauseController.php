<?php

namespace App\Http\Controllers;

use App\Models\Training;
use App\Models\VatssaRequest;
use App\Services\VatssaPause;
use App\Services\VatssaTheory;
use App\Services\VatssaTheoryStage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * VATSSA: pause with an end date (staff with training.update), and "Request leave of
 * absence" for the student and their mentors, which raises a task for staff.
 */
class VatssaPauseController extends Controller
{
    public function pause(Request $request, Training $training, VatssaPause $pause): RedirectResponse
    {
        $this->authorize('update', $training);

        return VatssaTheoryStage::oneAtATime($training->id, fn () => $this->pauseNow($request, $training->fresh(), $pause));
    }

    private function pauseNow(Request $request, Training $training, VatssaPause $pause): RedirectResponse
    {
        if (! $training->status->isOpen()) {
            return back()->withErrors('This training is closed, so it cannot be paused.');
        }
        if ($why = $pause->whyNot($training)) {
            return back()->withErrors($why);
        }
        $data = $request->validate([
            'until' => 'required|date_format:Y-m-d|after:today',
            'reason' => 'required|string|min:3|max:500',
            'mentor' => 'nullable|in:keep,remove',
        ]);
        // Pausing approves an open leave request, and keeps to the choice of the mentor who asked.
        $leave = VatssaRequest::openLeave($training);
        $release = $leave?->mentorChoice() ?? ($data['mentor'] ?? 'keep') === 'remove';
        $pause->pause($training, Carbon::createFromFormat('Y-m-d', $data['until'])->startOfDay(), $data['reason'], Auth::user(), $release);
        if ($leave) {
            $leave->forceFill(['status' => VatssaRequest::DONE, 'closed_by' => Auth::id(), 'closed_at' => now()])->save();
            app(VatssaTheory::class)->log($training, 'Request done: ' . $leave->label() . '.', Auth::user());
        }

        return back()->withSuccess('Training paused.');
    }

    public function resume(Training $training, VatssaPause $pause): RedirectResponse
    {
        $this->authorize('update', $training);
        $pause->resume($training, Auth::user());

        return back()->withSuccess('Training resumed.');
    }
}
