<?php

namespace App\Http\Controllers;

use App\Helpers\TrainingStatus;
use App\Models\Training;
use App\Models\User;
use App\Services\VatssaMoodleException;
use App\Services\VatssaTheoryFlow;
use App\Services\VatssaTheoryStage;
use App\Services\VatssaVatsimFacts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * VATSSA (22 Dec): "Update now" on the member page. Asks every source for this member again: VATSIM (the facts
 * lookup, front of the line, and the Query user cache), the ATC hours (after the response, one VATSIM call),
 * the Discord roles (queued for the bot) and Moodle (the cached account and courses, and the exam attempts
 * of an open training). Once a minute per member: the VATSIM limit is shared by the whole box.
 */
class VatssaMemberRefreshController extends Controller
{
    public function store(User $user): RedirectResponse
    {
        abort_unless(Auth::user()->can('vatssaQueryUser') && Auth::user()->can('view', $user), 403);
        if (! Cache::add('vatssa-member-refresh-' . $user->id, true, 60)) {
            return back()->withErrors('This member was updated less than a minute ago. Try again in a moment.');
        }

        VatssaVatsimFacts::refresh($user->id);
        Cache::forget("vatssa:vatsim-public:{$user->id}");
        dispatch(fn () => Artisan::call('update:atc:hours', ['user' => [$user->id]]))->afterResponse();
        if (Auth::user()->can('vatssaDiscordSync', $user)) {
            VatssaDiscordSyncController::queue([$user->id], 'button', Auth::id(), 0, true);
        }

        $moodle = '';
        if (VatssaTheoryStage::on()) {
            Cache::forget('vatssa-moodle-member-' . $user->id);
            Cache::forget('vatssa-moodle-down');
            try {
                Training::where('user_id', $user->id)->whereIn('status', [TrainingStatus::IN_QUEUE->value, TrainingStatus::PRE_TRAINING->value])
                    ->get()->each(fn (Training $t) => app(VatssaTheoryFlow::class)->pullAttempts($t));
            } catch (VatssaMoodleException $e) {
                $moodle = ' Moodle could not be reached: ' . $e->getMessage();
            }
        }

        return back()->withSuccess('Update requested for ' . $user->first_name . '. Moodle is read now; VATSIM, the ATC hours and the Discord roles follow within a minute or two.' . $moodle);
    }
}
