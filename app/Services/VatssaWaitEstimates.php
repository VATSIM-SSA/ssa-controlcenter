<?php

namespace App\Services;

use App\Models\Training;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * VATSSA: the average wait for a mentor, per area and rating: from the queue date to
 * the first mentor assigned after it, over trainings that got a mentor in the last
 * 12 months. Replaces upstream's queue estimate, which counts In queue time our flow
 * no longer has. Filled nightly by vatssa:wait-estimates.
 */
class VatssaWaitEstimates
{
    public const MIN_SAMPLE = 3;

    /** @var Collection<string, object>|null every row, keyed "area:rating"; loaded once per request */
    private ?Collection $rows = null;

    public function recompute(): int
    {
        $this->rows = null;
        $rows = DB::table('vatssa_training_meta as m')
            ->join('trainings as t', 't.id', '=', 'm.training_id')
            ->join('rating_training as rt', 'rt.training_id', '=', 't.id')
            ->whereNotNull('m.queue_date')
            ->select('t.id', 't.area_id', 'rt.rating_id', 'm.queue_date')
            ->get();

        $firstMentor = DB::table('training_activity')
            ->where('type', 'MENTOR')->whereNotNull('new_data')
            ->whereIn('training_id', $rows->pluck('id')->unique())
            ->select('training_id', 'created_at')->orderBy('created_at')->get()->groupBy('training_id');

        $samples = [];
        foreach ($rows as $row) {
            $queued = Carbon::parse($row->queue_date);
            $assigned = collect($firstMentor->get($row->id, []))->first(fn ($a) => Carbon::parse($a->created_at)->gte($queued));
            if (! $assigned || Carbon::parse($assigned->created_at)->lt(now()->subMonths(12))) {
                continue;
            }
            $samples[$row->area_id . ':' . $row->rating_id][] = $queued->diffInSeconds(Carbon::parse($assigned->created_at), true) / 86400;
        }

        // In one go, so nobody reads an empty table halfway through.
        DB::transaction(function () use ($samples) {
            DB::table('vatssa_wait_estimates')->delete();
            foreach ($samples as $key => $days) {
                [$area, $rating] = explode(':', $key);
                DB::table('vatssa_wait_estimates')->insert([
                    'area_id' => (int) $area,
                    'rating_id' => (int) $rating,
                    'avg_days' => round(array_sum($days) / count($days), 1),
                    'sample_size' => count($days),
                    'computed_at' => now(),
                ]);
            }
        });

        return count($samples);
    }

    public function daysFor(int $areaId, int $ratingId): ?float
    {
        $this->rows ??= DB::table('vatssa_wait_estimates')->get()->keyBy(fn ($r) => $r->area_id . ':' . $r->rating_id);
        $row = $this->rows->get($areaId . ':' . $ratingId);

        return $row && $row->sample_size >= self::MIN_SAMPLE ? (float) $row->avg_days : null;
    }

    public function describeDays(?float $days): string
    {
        if ($days === null) {
            return 'not known yet';
        }
        if ($days < 1) {
            return 'under a day';
        }
        if ($days < 14) {
            return 'about ' . (int) round($days) . ' days';
        }

        return 'about ' . (int) round($days / 7) . ' weeks';
    }

    /**
     * For a training: the longest wait among its ratings.
     */
    public function describe(Training $training): string
    {
        $days = $training->ratings->map(fn ($r) => $this->daysFor($training->area_id, $r->id))->filter()->max();

        return $this->describeDays($days);
    }
}
