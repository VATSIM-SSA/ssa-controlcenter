<?php

namespace App\Services;

use App\Helpers\TrainingStatus;
use App\Models\Training;
use App\Models\VatssaTrainingMeta;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * VATSSA: the five pipelines (one Pipeline Coordinator each) and the waiting list for a mentor.
 * The one place that decides which pipeline a training is in and where it stands in the queue;
 * Open requests, the staff bar, My training and the Theory list all read from here.
 */
class VatssaPipelines
{
    /** VATSSA trains up to C1; endorsement-only trainings have their own pipeline. */
    public const ALL = ['S1', 'S2', 'S3', 'C1', 'Endorsements'];

    /** The statuses a training waits in: In queue is the theory stage, Pre-training the waiting list. */
    public const WAITING = [TrainingStatus::IN_QUEUE, TrainingStatus::PRE_TRAINING];

    /**
     * The pipeline: the highest VATSIM rating trained, anything above C1 counted as C1, or
     * Endorsements when only endorsement ratings are trained.
     */
    public static function of(Training $training): string
    {
        $rating = $training->getHighestVatsimRating();
        if ($rating === null) {
            return 'Endorsements';
        }

        return in_array($rating->name, self::ALL, true) ? $rating->name : 'C1';
    }

    public static function isWaiting(Training $training): bool
    {
        return in_array($training->status, self::WAITING, true);
    }

    /** Training with a mentor: Active training or Awaiting exam (upstream's isInProgress also counts Pre-training). */
    public static function inTraining(Training $training): bool
    {
        return in_array($training->status, [TrainingStatus::ACTIVE_TRAINING, TrainingStatus::AWAITING_EXAM], true);
    }

    /**
     * On the priority list, ahead of the waiting list: an Active training that lost its mentor, or
     * a waiting-list training the ATC Training Manager moved there. Leaves it when a mentor is assigned.
     * Never while paused: it joins on the day the pause ends (Daniël, 30 Nov).
     */
    public static function isPriority(Training $training, ?VatssaTrainingMeta $meta = null): bool
    {
        $meta ??= VatssaTrainingMeta::peek($training);

        return $meta->mentor_lost_at !== null
            && in_array($training->status, [TrainingStatus::ACTIVE_TRAINING, TrainingStatus::PRE_TRAINING], true)
            && ! ($training->status === TrainingStatus::ACTIVE_TRAINING && $meta->isPaused($training))
            && $training->mentors->isEmpty();
    }

    /**
     * Waiting for something other than training: the Theory stage, the waiting list, or Active
     * training without a mentor (the priority list, or on leave before joining it).
     */
    public static function notTraining(Training $training): bool
    {
        return self::isWaiting($training) || (self::inTraining($training) && $training->mentors->isEmpty());
    }

    /** When the training joined the waiting list: its queue date, else when it was created. */
    public static function since(Training $training, ?VatssaTrainingMeta $meta = null): CarbonInterface
    {
        return ($meta ?? VatssaTrainingMeta::peek($training))->queue_date ?? $training->created_at;
    }

    /**
     * Everyone on the waiting list of one pipeline (theory done, not yet with a mentor), in
     * queue-date order. Each training carries `vatssa_since`.
     *
     * @return Collection<int, Training>
     */
    public static function waitingList(string $pipeline): Collection
    {
        $trainings = Training::whereIn('status', array_map(fn ($s) => $s->value, self::WAITING))->with(['user', 'ratings', 'mentors'])->get();
        $metas = VatssaTrainingMeta::peekMany($trainings);

        return $trainings
            ->filter(fn (Training $t) => $metas[$t->id]->theoryDone() && $metas[$t->id]->mentor_lost_at === null && self::of($t) === $pipeline)
            ->each(fn (Training $t) => $t->vatssa_since = self::since($t, $metas[$t->id]))
            ->sort(fn (Training $a, Training $b) => self::queueKey($a, $metas[$a->id]) <=> self::queueKey($b, $metas[$b->id]))
            ->values();
    }

    /**
     * The waiting-list order: the queue date; on the same date, whose theory was done first as first
     * recorded; then who applied first (Daniël, 2 Dec).
     *
     * @return array<int, int>
     */
    public static function queueKey(Training $training, ?VatssaTrainingMeta $meta = null): array
    {
        $meta ??= VatssaTrainingMeta::peek($training);

        return [self::since($training, $meta)->getTimestamp(), $meta->theory_state_at?->getTimestamp() ?? PHP_INT_MAX,
            $training->created_at?->getTimestamp() ?? 0, (int) $training->id];
    }

    /**
     * Everyone on the priority list of one pipeline, in the order they joined it (oldest first).
     *
     * @return Collection<int, Training>
     */
    public static function priorityList(string $pipeline): Collection
    {
        $trainings = Training::whereIn('status', [TrainingStatus::ACTIVE_TRAINING->value, TrainingStatus::PRE_TRAINING->value])->with(['ratings', 'mentors'])->get();
        $metas = VatssaTrainingMeta::peekMany($trainings);

        return $trainings->filter(fn (Training $t) => self::isPriority($t, $metas[$t->id]) && self::of($t) === $pipeline)
            ->sortBy(fn (Training $t) => [$metas[$t->id]->mentor_lost_at->getTimestamp(), $t->id])->values();
    }

    /**
     * Place on its pipeline's priority list as [position, of], or null when not on it.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function priorityPosition(Training $training): ?array
    {
        if (! self::isPriority($training)) {
            return null;
        }
        $list = self::priorityList(self::of($training));
        $index = $list->search(fn (Training $t) => $t->id === $training->id);

        return $index === false ? null : [$index + 1, $list->count()];
    }

    /**
     * Place on its pipeline's waiting list as [position, of], or null when not waiting.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function position(Training $training): ?array
    {
        if (! self::isWaiting($training) || ! VatssaTrainingMeta::peek($training)->theoryDone()) {
            return null;
        }
        $list = self::waitingList(self::of($training));
        $index = $list->search(fn (Training $t) => $t->id === $training->id);

        return $index === false ? null : [$index + 1, $list->count()];
    }
}
