<?php

namespace App\Services;

use App\Http\Controllers\TrainingController;
use App\Models\Training;
use App\Models\User;
use App\Models\VatssaTheoryExam;
use App\Models\VatssaTrainingMeta;
use App\Notifications\VatssaTemplatedNotification;

/**
 * VATSSA: send one templated email about a training, with its placeholders filled in.
 * Nothing is sent while VATSSA_THEORY_AUTOMATION is off, so the texts can be approved first.
 */
class VatssaTrainingMail
{
    /**
     * @param  array<string, string>  $extra
     * @param  array{0: string, 1: string}|null  $button  [url, label] for a button under the text
     */
    public function send(Training $training, string $key, array $extra = [], bool $bccNewRequestStaff = false, ?array $button = null): void
    {
        if (! VatssaTheoryStage::automation()) {
            return;
        }

        $training->loadMissing('user', 'area', 'ratings', 'mentors');
        $training->user->notify(new VatssaTemplatedNotification($training, $key, $extra + $this->vars($training), $bccNewRequestStaff, $button));
    }

    /**
     * An email to a mentor about one of their students (the mentor_ and student_ templates).
     *
     * @param  array<string, string>  $extra
     */
    public function sendToMentor(User $mentor, Training $training, string $key, array $extra = []): void
    {
        if (! VatssaTheoryStage::automation()) {
            return;
        }

        $training->loadMissing('user', 'area', 'ratings', 'mentors');
        $mentor->notify(new VatssaTemplatedNotification($training, $key, $extra + $this->vars($training)));
    }

    /**
     * @return array<string, string>
     */
    public function vars(Training $training): array
    {
        $exam = VatssaTheoryExam::whereIn('rating_id', $training->ratings->pluck('id'))->where('active', true)->first();
        $platform = rtrim((string) config('vatssa.moodle.public_url'), '/');
        $meta = VatssaTrainingMeta::for($training);

        return [
            'first_name' => (string) $training->user->first_name,
            'student' => (string) $training->user->name,
            'rating' => $training->getInlineRatings(),
            'type' => strtolower((string) (TrainingController::$types[$training->type]['text'] ?? '')),
            'area' => (string) $training->area?->name,
            'platform_link' => $platform,
            'course_link' => $exam ? $platform . '/course/view.php?id=' . $exam->moodle_course_id : $platform,
            'wait' => app(VatssaWaitEstimates::class)->describe($training),
            'mentor' => $training->mentors->pluck('name')->implode(', ') ?: 'not assigned yet',
            'pause_until' => $meta->paused_until?->toEuropeanDate() ?? '',
            'reason' => (string) ($meta->pause_reason ?? ''),
            'exam' => $exam?->rating?->name ?? $training->getInlineRatings(),
            'attempts' => '',
            'moodle_step' => '',
            'deadline' => '',
        ];
    }
}
