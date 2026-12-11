<?php

namespace App\Http\Controllers;

use App\Models\Training;
use App\Models\VatssaTheoryResult;
use App\Models\VatssaTrainingMeta;
use App\Services\VatssaPipelines;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * VATSSA: the Theory list (ATC Training Manager and admins), and the order of Open requests.
 * Pipelines and the waiting list are VatssaPipelines.
 */
class VatssaTheoryListController extends Controller
{
    public function index(): View
    {
        abort_unless(auth()->user()->hasPermission('training.theory.manage'), 403);

        $trainings = Training::whereIn('status', array_map(fn ($s) => $s->value, VatssaPipelines::WAITING))
            ->with(['user', 'area', 'ratings'])->orderBy('created_at')->get();
        $metas = VatssaTrainingMeta::peekMany($trainings);
        $trainings = $trainings->reject(fn (Training $t) => $metas[$t->id]->theoryDone())->values();
        $results = VatssaTheoryResult::whereIn('user_id', $trainings->pluck('user_id'))->where('source', 'moodle')->get()->groupBy('user_id');

        return view('vatssa.training.theory-list', compact('trainings', 'metas', 'results'));
    }

    /**
     * Open requests without the Theory stage: the priority list first (lost a mentor, or moved there;
     * in the order they joined it), then the waiting list (queue-date order), then everything else.
     * Each training gets its meta attached (VatssaTrainingMeta::peekMany).
     *
     * @param  Collection<int, Training>  $open
     * @return Collection<int, Training>
     */
    public static function orderOpen(Collection $open): Collection
    {
        $metas = VatssaTrainingMeta::peekMany($open);
        $visible = $open->reject(fn (Training $t) => VatssaPipelines::isWaiting($t) && ! $metas[$t->id]->theoryDone());

        $needsMentor = $visible->filter(fn (Training $t) => VatssaPipelines::isPriority($t, $metas[$t->id]))
            ->sortBy(fn (Training $t) => $metas[$t->id]->mentor_lost_at->getTimestamp())
            ->each(fn (Training $t) => $t->vatssa_needs_mentor = true);
        $waiting = $visible->diffKeys($needsMentor)->filter(fn (Training $t) => VatssaPipelines::isWaiting($t))
            ->sort(fn (Training $a, Training $b) => VatssaPipelines::queueKey($a, $metas[$a->id]) <=> VatssaPipelines::queueKey($b, $metas[$b->id]));

        return $needsMentor->concat($waiting)->concat($visible->diffKeys($needsMentor)->diffKeys($waiting))->values();
    }
}
