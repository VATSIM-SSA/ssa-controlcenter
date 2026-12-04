<?php

namespace App\Services;

use App\Models\Training;
use App\Models\VatssaTheoryExam;
use App\Models\VatssaTrainingMeta;

/**
 * VATSSA: Moodle enrolment for a training.
 *
 * Enrols in the course of every rating on the training and every course below it.
 * Refresh, Transfer, Fast-track and Familiarisation (every type but Standard) also go
 * into the exam's override group, which opens the exam without the rest of the course.
 * Enrolments are never suspended or removed.
 */
class VatssaEnrolment
{
    public const ENROLLED = 'enrolled';

    public const NO_ACCOUNT = 'no_account';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    /** No exam is linked to its ratings yet: nothing to enrol in. */
    public const NO_EXAM = 'no_exam';

    public function __construct(private VatssaMoodleClient $moodle, private VatssaTheory $theory) {}

    public function enrol(Training $training, bool $resetAttempts): string
    {
        $meta = VatssaTrainingMeta::for($training);
        if ($meta->moodle_override_by) {
            // Counts as enrolled, so the retry job leaves it alone.
            $meta->forceFill(['moodle_sync_state' => 'skipped', 'moodle_sync_error' => null, 'enrolled' => true])->save();

            return self::SKIPPED;
        }

        // Not enrolled in anything, so not marked enrolled: the sync enrols it once an exam is linked.
        $exams = $this->theory->examsFor($training);
        if ($exams->isEmpty()) {
            // An earlier failure was for other ratings: nothing is failing now, so no alert either.
            $meta->forceFill(['moodle_sync_state' => 'pending', 'moodle_sync_error' => null, 'moodle_sync_since' => null])->save();

            return self::NO_EXAM;
        }

        try {
            $moodleUserId = $this->moodle->userIdFor($training->user_id);
            if (! $moodleUserId) {
                $meta->forceFill(['moodle_sync_state' => 'no_account', 'moodle_sync_error' => null, 'moodle_sync_since' => null])->save();

                return self::NO_ACCOUNT;
            }

            $courses = $exams->flatMap(fn (VatssaTheoryExam $e) => $e->courseIds())->unique();
            foreach ($courses as $courseId) {
                $this->moodle->enrol($moodleUserId, (int) $courseId);
            }

            if ((int) $training->type !== 1) {
                foreach ($exams as $exam) {
                    if ($exam->override_group_id) {
                        $this->moodle->addToGroup($moodleUserId, (int) $exam->override_group_id);
                    }
                }
            }

            if ($resetAttempts && ! $meta->attempts_reset) {
                foreach ($exams as $exam) {
                    if (! $this->theory->hasPassed($training->user_id, $exam->rating_id)) {
                        $info = $this->moodle->examAttempts((int) $exam->moodle_quiz_id, $moodleUserId);
                        if ((int) $info['attempts_allowed'] === 0) {
                            continue; // unlimited in Moodle: a limit would only take attempts away
                        }
                        $this->moodle->setUserAttempts((int) $exam->moodle_quiz_id, $moodleUserId,
                            $info['attempts_used'] + (int) config('vatssa.moodle.attempts_per_training', 3));
                    }
                }
                $meta->attempts_reset = true;
            }

            $meta->forceFill(['enrolled' => true, 'moodle_sync_state' => 'ok', 'moodle_sync_error' => null, 'moodle_sync_since' => null, 'moodle_alerted' => false])->save();

            return self::ENROLLED;
        } catch (VatssaMoodleException $e) {
            $meta->forceFill([
                'moodle_sync_state' => 'failed',
                'moodle_sync_error' => mb_substr($e->getMessage(), 0, 500),
                'moodle_sync_since' => $meta->moodle_sync_since ?? now(),
            ])->save();

            return self::FAILED;
        }
    }

    /**
     * Raise the student's attempt limit on one exam by $extra. Throws on failure.
     */
    /**
     * Lower the Moodle limit again by what was granted on this training, never below what is already used.
     */
    public function revokeAttempts(Training $training, VatssaTheoryExam $exam): void
    {
        $granted = (int) VatssaTrainingMeta::for($training)->attempts_granted;
        $moodleUserId = $this->moodle->userIdFor($training->user_id);
        if ($granted === 0 || ! $moodleUserId) {
            return;
        }
        $info = $this->moodle->examAttempts((int) $exam->moodle_quiz_id, $moodleUserId);
        if ((int) $info['attempts_allowed'] === 0) {
            return; // unlimited in Moodle: nothing to lower
        }
        $this->moodle->setUserAttempts((int) $exam->moodle_quiz_id, $moodleUserId, max((int) $info['attempts_allowed'] - $granted, (int) $info['attempts_used']));
    }

    public function grantAttempts(Training $training, VatssaTheoryExam $exam, int $extra): void
    {
        $moodleUserId = $this->moodle->userIdFor($training->user_id);
        if (! $moodleUserId) {
            throw new VatssaMoodleException('This member has no Moodle account yet.');
        }

        $info = $this->moodle->examAttempts((int) $exam->moodle_quiz_id, $moodleUserId);
        if ((int) $info['attempts_allowed'] === 0) {
            return; // unlimited in Moodle: nothing to raise
        }
        $this->moodle->setUserAttempts((int) $exam->moodle_quiz_id, $moodleUserId, max($info['attempts_allowed'], $info['attempts_used']) + $extra);

        $meta = VatssaTrainingMeta::for($training);
        $meta->attempts_granted += $extra;
        $meta->save();
    }
}
