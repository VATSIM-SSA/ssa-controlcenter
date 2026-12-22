<?php

namespace App\Http\Controllers;

use App\Helpers\InterestStatus;
use App\Helpers\TrainingStatus;
use App\Models\Endorsement;
use App\Models\Rating;
use App\Models\Training;
use App\Models\TrainingExamination;
use App\Models\TrainingInterest;
use App\Models\User;
use App\Models\VatssaEmailLog;
use App\Models\VatssaRequest;
use App\Models\VatssaTheoryResult;
use App\Models\VatssaTrainingMeta;
use App\Services\VatssaPipelines;
use App\Services\VatssaTheory;
use App\Services\VatssaTheoryStage;
use App\Services\VatssaTrainingRules;
use App\Services\VatssaWaitEstimates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * VATSSA: the student's "My training" page and the "Theory and waiting" statistics.
 */
class VatssaTheoryPagesController extends Controller
{
    public function myTraining(): View|RedirectResponse
    {
        abort_unless(VatssaTheoryStage::on(), 404); // the page describes the theory stage
        $user = Auth::user();
        $training = Training::where('user_id', $user->id)->where('status', '>=', TrainingStatus::IN_QUEUE->value)->latest('id')->first();
        if ($training) {
            return redirect()->route('training.show', $training->id); // one page for the student's training (4 Dec)
        }
        $examFor = Training::where('user_id', $user->id)->where('status', TrainingStatus::COMPLETED->value)
            ->where('closed_at', '>=', today())->with(['area', 'ratings', 'mentors'])->latest('id')->first();

        return view('vatssa.training.my-training', ['passedToday' => $examFor ? $this->journey($examFor)['passedToday'] : null]);
    }

    /**
     * What the student's own training page shows on top (the steps and what to do now) and the emails sent to them.
     *
     * @return array<string, mixed>
     */
    public function journey(Training $training): array
    {
        $training->loadMissing(['area', 'ratings', 'mentors']);
        $meta = VatssaTrainingMeta::peek($training);
        $exams = app(VatssaTheory::class)->examsFor($training);
        $results = VatssaTheoryResult::where('user_id', $training->user_id)->with('rating')->orderByDesc('finished_at')->get();
        $emails = VatssaEmailLog::where('user_id', $training->user_id)->where('category', 'training')->orderByDesc('sent_at')->limit(50)->get();
        $wait = $training->status->isOpen() ? app(VatssaWaitEstimates::class)->describe($training) : null;
        // The student sees their place in the list (Daniël, 22 Dec: positions may be public).
        $queuePlace = VatssaPipelines::position($training)[0] ?? null;

        // The practical exam: a pass today is congratulated (also once the training is completed), a fail
        // explains what happens next (Daniël, 2 Dec).
        $lastExam = TrainingExamination::where('training_id', $training->id)->latest('id')->first();
        $passedToday = $lastExam && strtoupper((string) $lastExam->result) === 'PASSED'
            && Carbon::parse($lastExam->examination_date)->isToday() && ! VatssaTrainingRules::mentorFinishes($training) ? $training : null;
        $failedExam = $lastExam && strtoupper((string) $lastExam->result) === 'FAILED' && VatssaPipelines::inTraining($training);

        return compact('training', 'meta', 'exams', 'results', 'emails', 'wait', 'queuePlace', 'passedToday', 'failedExam');
    }

    /**
     * The training types a member can have, for the create and edit forms (VatssaTrainingRules).
     */
    public function trainingOptions(User $user): JsonResponse
    {
        abort_unless(Auth::user()->can('create', Training::class), 403);

        return response()->json(VatssaTrainingRules::options($user));
    }

    /**
     * Reports → Pipeline overview (3 Dec): where every open training stands today, per pipeline, all areas.
     */
    public function pipeline(): View
    {
        abort_unless(Auth::user()->hasPermission('training.statistics.view'), 403);

        $open = Training::where('status', '>=', TrainingStatus::IN_QUEUE->value)->with(['ratings', 'mentors'])->get();
        $metas = VatssaTrainingMeta::peekMany($open);
        $soloUsers = Endorsement::where('type', 'SOLO')->where('revoked', false)->where('expired', false)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>', now()))->pluck('user_id')->flip();
        $checks = TrainingInterest::whereIn('training_id', $open->pluck('id'))->whereNull('confirmed_at')
            ->where('expired', InterestStatus::NOT_EXPIRED)->pluck('training_id')->flip();
        $tasks = VatssaRequest::open()->whereIn('training_id', $open->pluck('id'))->get()->groupBy('training_id');

        $blank = ['theory' => 0, 'waiting' => 0, 'priority' => 0, 'training' => 0, 'mentoring' => 0, 'leave' => 0, 'checks' => 0,
            'exam' => 0, 'solos' => 0, 'tasks' => 0, 'longest' => null];
        $rows = array_fill_keys(VatssaPipelines::ALL, $blank);
        foreach ($open as $t) {
            $m = $metas[$t->id];
            $row = &$rows[VatssaPipelines::of($t)];
            $row['tasks'] += $tasks->get($t->id)?->count() ?? 0;
            if (VatssaPipelines::isWaiting($t) && ! $m->theoryDone()) {
                $row['theory']++;
            } elseif (VatssaPipelines::isPriority($t, $m)) {
                $row['priority']++;
            } elseif (VatssaPipelines::isWaiting($t)) {
                $row['waiting']++;
                $days = (int) VatssaPipelines::since($t, $m)->diffInDays(now(), true);
                $row['longest'] = max($row['longest'] ?? 0, $days);
            } elseif ($t->status === TrainingStatus::AWAITING_EXAM) {
                $row['exam']++;
                $row['solos'] += $soloUsers->has($t->user_id) ? 1 : 0;
            } elseif ($t->status === TrainingStatus::ACTIVE_TRAINING) {
                $row['training']++;
                $m->isPaused($t) ? $row['leave']++ : ($t->mentors->isNotEmpty() ? $row['mentoring']++ : null);
                $row['checks'] += $checks->has($t->id) ? 1 : 0;
                $row['solos'] += $soloUsers->has($t->user_id) ? 1 : 0;
            }
            unset($row);
        }
        $total = $blank;
        foreach ($rows as $row) {
            foreach ($row as $k => $v) {
                $total[$k] = $k === 'longest' ? max($total[$k] ?? 0, $v ?? 0) : $total[$k] + $v;
            }
        }
        $overdue = VatssaRequest::open()->where('created_at', '<', now()->subWeek())->count();

        return view('vatssa.training.pipeline', compact('rows', 'total', 'overdue'));
    }

    public function stats(Request $request): View
    {
        abort_unless(Auth::user()->hasPermission('training.statistics.view'), 403);

        $data = $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);
        $from = isset($data['from']) ? Carbon::parse($data['from'])->startOfDay() : now()->subMonths(12)->startOfDay();
        $to = isset($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();

        // All areas and training types together, one row per pipeline (S1, S2, S3, C1, Endorsements)
        // and a total (Daniël, 29 Nov). Loaded once, sliced in memory.
        $data = $this->statsData($from, $to);
        $byPipeline = $data['trainings']->groupBy('pipeline');
        $rows = [];
        foreach (VatssaPipelines::ALL as $pipeline) {
            $rows[] = $this->row($pipeline, $byPipeline->get($pipeline, collect()), $data);
        }
        $rows[] = $this->row('All', $data['trainings'], $data);

        $closures = DB::table('trainings')->where('status', '<', 0)->where('status', '!=', TrainingStatus::COMPLETED->value)
            ->whereBetween('closed_at', [$from, $to])
            ->select('status', DB::raw("COALESCE(closed_reason, '') as reason"), DB::raw('COUNT(*) as n'))
            ->groupBy('status', 'reason')->orderByDesc('n')->limit(30)->get();

        $overrides = VatssaTrainingMeta::whereIn('theory_state', [VatssaTrainingMeta::OVERRIDDEN, VatssaTrainingMeta::NOT_REQUIRED])
            ->whereBetween('theory_state_at', [$from, $to])->whereNotNull('theory_state_by')
            ->select('theory_state_by', 'theory_state', DB::raw('COUNT(*) as n'))->groupBy('theory_state_by', 'theory_state')->get();

        $quarter = $this->quarter($request);

        return view('vatssa.training.stats', compact('rows', 'closures', 'overrides', 'from', 'to', 'quarter'));
    }

    /**
     * Everything the statistics rows need, in one pass.
     *
     * @return array<string, mixed>
     */
    private function statsData(Carbon $from, Carbon $to): array
    {
        $pairs = DB::table('rating_training')->join('trainings', 'trainings.id', '=', 'rating_training.training_id')
            ->select('rating_training.rating_id', 'trainings.id', 'trainings.type', 'trainings.user_id', 'trainings.status', 'trainings.created_at', 'trainings.started_at', 'trainings.closed_at', 'trainings.theory_completed')
            ->get();
        $ids = $pairs->pluck('id')->unique()->values();
        $ratings = Rating::all()->keyBy('id');
        $activeIds = $pairs->where('status', TrainingStatus::ACTIVE_TRAINING->value)->pluck('id')->unique();

        return [
            'pairs' => $pairs,
            'trainings' => $pairs->groupBy('id')->map(function ($set) use ($ratings) {
                // The pipeline, as VatssaPipelines::of: highest VATSIM rating, above C1 counts as C1, none is Endorsements.
                $top = $set->map(fn ($p) => $ratings->get($p->rating_id))->filter(fn ($r) => $r && $r->vatsim_rating !== null)->sortByDesc(fn ($r) => $r->vatsim_rating->value)->first();
                $t = $set->first();
                $t->pipeline = ! $top ? 'Endorsements' : (in_array($top->name, VatssaPipelines::ALL, true) ? $top->name : 'C1');

                return $t;
            })->values(),
            'metas' => VatssaTrainingMeta::whereIn('training_id', $ids)->get()->keyBy('training_id'),
            'attempts' => VatssaTheoryResult::where('source', 'moodle')->whereBetween('finished_at', [$from, $to])->get()->groupBy('rating_id'),
            'reports' => DB::table('training_reports')->whereIn('training_id', $ids)->select('training_id', DB::raw('COUNT(*) as n'))->groupBy('training_id')->pluck('n', 'training_id'),
            'firstExams' => DB::table('training_examinations')->whereBetween('examination_date', [$from, $to])->orderBy('examination_date')->get()->groupBy('training_id')->map->first(),
            'mentorsOf' => DB::table('training_mentor')->whereIn('training_id', $activeIds)->get()->groupBy('training_id')->map(fn ($set) => $set->pluck('user_id')),
            'from' => $from,
            'to' => $to,
        ];
    }

    /**
     * One row of the report: a set of trainings (one pipeline, or all).
     *
     * @param  Collection<int, object>  $trainings
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function row(string $label, Collection $trainings, array $data): array
    {
        [$from, $to, $metas] = [$data['from'], $data['to'], $data['metas']];
        $done = fn ($t) => $metas->get($t->id)?->theoryDone() ?? (bool) $t->theory_completed;
        $waitingStatuses = array_map(fn ($s) => $s->value, VatssaPipelines::WAITING);

        $open = $trainings->whereIn('status', $waitingStatuses);
        $inTheory = $open->reject($done);
        $waiting = $open->filter(fn ($t) => $done($t) && $metas->get($t->id)?->queue_date);
        $waits = $waiting->map(fn ($t) => $metas->get($t->id)->queue_date->diffInSeconds(now(), true) / 86400);

        // Exam attempts by the students of these trainings, on these trainings' ratings.
        $ids = $trainings->pluck('id')->flip();
        $keys = $data['pairs']->filter(fn ($p) => $ids->has($p->id))->map(fn ($p) => $p->user_id . ':' . $p->rating_id)->flip();
        $attempts = $data['attempts']->flatten(1)->filter(fn ($a) => $keys->has($a->user_id . ':' . $a->rating_id));
        $students = $attempts->groupBy(fn ($a) => $a->user_id . ':' . $a->rating_id);
        $passedStudents = $students->filter(fn ($a) => $a->contains('passed', true));
        $first = $attempts->where('attempt_number', 1);

        $toPass = $trainings->map(function ($t) use ($metas, $from, $to) {
            $m = $metas->get($t->id);

            return $m && $m->theory_state === VatssaTrainingMeta::PASSED && $m->theory_state_at?->between($from, $to)
                ? Carbon::parse($t->created_at)->diffInSeconds($m->theory_state_at, true) / 86400 : null;
        })->filter();
        // Waited for a mentor: queue date to the start of Active training, for trainings started in the period.
        $waited = $trainings->map(function ($t) use ($metas, $from, $to) {
            $q = $metas->get($t->id)?->queue_date;

            return $q && $t->started_at && Carbon::parse($t->started_at)->between($from, $to) ? $q->diffInSeconds(Carbon::parse($t->started_at), true) / 86400 : null;
        })->filter();

        $completed = $trainings->where('status', TrainingStatus::COMPLETED->value)->filter(fn ($t) => $t->closed_at && Carbon::parse($t->closed_at)->between($from, $to));
        $sessions = $completed->isEmpty() ? null : $completed->sum(fn ($t) => $data['reports'][$t->id] ?? 0) / $completed->count();
        $firstExams = $trainings->map(fn ($t) => $data['firstExams'][$t->id] ?? null)->filter();
        $active = $trainings->where('status', TrainingStatus::ACTIVE_TRAINING->value);
        $mentors = $active->flatMap(fn ($t) => $data['mentorsOf'][$t->id] ?? collect())->unique()->count();

        return [
            'pipeline' => $label,
            'in_theory' => $inTheory->count(),
            'pass_rate' => $students->isEmpty() ? null : round(100 * $passedStudents->count() / $students->count()),
            'first_pass_rate' => $first->isEmpty() ? null : round(100 * $first->where('passed', true)->count() / $first->count()),
            'attempts_per_pass' => $passedStudents->isEmpty() ? null : round($passedStudents->map(fn ($a) => $a->sortBy('attempt_number')->takeUntil(fn ($x) => $x->passed)->count() + 1)->avg(), 1),
            'days_to_pass' => $toPass->isEmpty() ? null : round($toPass->avg(), 1),
            'attempts_granted' => (int) $trainings->sum(fn ($t) => $metas->get($t->id)?->attempts_granted ?? 0),
            'waiting_now' => $waiting->count(),
            'longest_wait' => $waits->isEmpty() ? null : round($waits->max(), 1),
            'average_wait_now' => $waits->isEmpty() ? null : round($waits->avg(), 1),
            'historical_wait' => $waited->isEmpty() ? null : round($waited->avg(), 1),
            'active' => $active->count(),
            'per_mentor' => $mentors ? round($active->count() / $mentors, 1) : null,
            'sessions_to_rating' => $sessions === null ? null : round($sessions, 1),
            'cpt_first_pass' => $firstExams->isEmpty() ? null : round(100 * $firstExams->where('result', 'PASSED')->count() / $firstExams->count()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function quarter(Request $request): array
    {
        $year = (int) $request->input('year', now()->year);
        $q = min(4, max(1, (int) $request->input('quarter', now()->quarter)));
        $start = Carbon::create($year, ($q - 1) * 3 + 1, 1)->startOfDay();
        $end = $start->copy()->addMonths(3)->subSecond();

        return [
            'year' => $year,
            'quarter' => $q,
            'sessions' => DB::table('training_reports')->whereBetween('report_date', [$start, $end])->count(),
            'cpts' => DB::table('training_examinations')->whereBetween('examination_date', [$start, $end])->count(),
            'cpt_passes' => DB::table('training_examinations')->whereBetween('examination_date', [$start, $end])->where('result', 'PASSED')->count(),
            'solos' => DB::table('endorsements')->where('type', 'SOLO')->whereBetween('valid_from', [$start, $end])->count(),
            'completed' => DB::table('trainings')->where('status', TrainingStatus::COMPLETED->value)->whereBetween('closed_at', [$start, $end])->count(),
            'closed' => DB::table('trainings')->where('status', '<', TrainingStatus::COMPLETED->value)->whereBetween('closed_at', [$start, $end])->count(),
            'theory_passes' => VatssaTheoryResult::where('passed', true)->where('source', 'moodle')->whereBetween('finished_at', [$start, $end])->count(),
        ];
    }
}
