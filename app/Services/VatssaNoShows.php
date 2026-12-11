<?php

namespace App\Services;

use App\Models\Training;
use App\Models\User;
use App\Models\VatssaNoShow;
use Carbon\Carbon;

/**
 * The no-show count (Daniël, 6 and 10 Dec). Staff add one directly, or by marking a mentor's No-show request
 * done. A plain count: no limit and nothing automatic beyond an email to the student each time. Staff decide
 * whether to close a training. Every change is on the timeline.
 */
class VatssaNoShows
{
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
        $this->theory->log($training, sprintf('No-show recorded%s: %s on this training.%s', $sessionOn ? ' for the session of ' . $sessionOn->toEuropeanDate() : '',
            VatssaNoShow::words($count), $note ? ' ' . $note : ''), $by);

        // The student hears about every no-show (Daniël, 6 Dec), with what the policy says.
        $this->mail->send($training, 'no_show_recorded', [
            'session' => $sessionOn ? $sessionOn->toEuropeanDate() : 'a recent date (reported ' . now()->toEuropeanDate() . ')',
            'no_shows' => VatssaNoShow::words($count),
        ]);

        return $noShow;
    }

    public function remove(VatssaNoShow $noShow, string $reason, User $by): void
    {
        $noShow->forceFill(['removed_by' => $by->id, 'removed_reason' => mb_substr($reason, 0, 500), 'removed_at' => now()])->save();
        VatssaNoShow::forgetCounts();
        $training = Training::findOrFail($noShow->training_id);
        $this->theory->log($training, sprintf('No-show removed (%s): %s on this training now. Reason: %s',
            $noShow->session_on ? 'session of ' . $noShow->session_on->toEuropeanDate() : 'recorded ' . $noShow->created_at->toEuropeanDate(),
            VatssaNoShow::words(VatssaNoShow::countFor($training->id)), $reason), $by);
    }
}
