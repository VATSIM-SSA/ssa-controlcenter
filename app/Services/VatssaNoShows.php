<?php

namespace App\Services;

use App\Models\Training;
use App\Models\User;
use App\Models\VatssaNoShow;
use App\Models\VatssaRequest;
use Carbon\Carbon;

/**
 * The no-show counter (Daniël, 6 Dec). Staff add one directly, or by marking a mentor's No-show request
 * done. At the second the student is warned by email; at the third staff get a task to decide whether
 * to close the training. Nothing closes by itself. Every change is on the timeline.
 */
class VatssaNoShows
{
    /** The start of the third-no-show task, so it is raised once while open. */
    public const TASK = 'Third no-show: close the training?';

    public function __construct(private VatssaTheory $theory, private VatssaTrainingMail $mail) {}

    public function add(Training $training, ?Carbon $sessionOn, ?string $note, User $by, ?int $requestId = null): VatssaNoShow
    {
        $note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 1000) : null;
        $noShow = VatssaNoShow::create([
            'training_id' => $training->id, 'session_on' => $sessionOn?->toDateString(), 'note' => $note,
            'request_id' => $requestId, 'created_by' => $by->id,
        ]);
        VatssaNoShow::forgetCounts();
        $count = VatssaNoShow::countFor($training->id);
        $this->theory->log($training, sprintf('No-show recorded%s: %d of %d.%s', $sessionOn ? ' for the session of ' . $sessionOn->toEuropeanDate() : '',
            $count, VatssaNoShow::LIMIT, $note ? ' ' . $note : ''), $by);

        // The student hears about every no-show (Daniël, 6 Dec): the first as a notice, the second as the
        // policy's warning, from the third that the training may be closed.
        $key = $count >= VatssaNoShow::LIMIT ? 'no_show_limit' : ($count === VatssaNoShow::WARN_AT ? 'no_show_warning' : 'no_show_recorded');
        $this->mail->send($training, $key, [
            'session' => $sessionOn ? $sessionOn->toEuropeanDate() : 'a recent date (reported ' . now()->toEuropeanDate() . ')',
            'no_shows' => (string) $count, 'limit' => (string) VatssaNoShow::LIMIT,
        ]);
        if ($count >= VatssaNoShow::LIMIT
            && ! VatssaRequest::open()->where('training_id', $training->id)->where('message', 'like', self::TASK . '%')->exists()) {
            VatssaRequest::create([
                'training_id' => $training->id, 'user_id' => $training->user_id, 'type' => 'other', 'created_by' => $by->id,
                'message' => self::TASK . ' The student has ' . $count . ' no-shows on this training, so the policy allows closing it. '
                    . 'Close it from More actions on the training page, or decline this task if it stays open. The student has been emailed that the training may be closed.',
            ]);
        }

        return $noShow;
    }

    public function remove(VatssaNoShow $noShow, string $reason, User $by): void
    {
        $noShow->forceFill(['removed_by' => $by->id, 'removed_reason' => mb_substr($reason, 0, 500), 'removed_at' => now()])->save();
        VatssaNoShow::forgetCounts();
        $training = Training::findOrFail($noShow->training_id);
        $this->theory->log($training, sprintf('No-show removed (%s): %d of %d now. Reason: %s',
            $noShow->session_on ? 'session of ' . $noShow->session_on->toEuropeanDate() : 'recorded ' . $noShow->created_at->toEuropeanDate(),
            VatssaNoShow::countFor($training->id), VatssaNoShow::LIMIT, $reason), $by);
    }
}
