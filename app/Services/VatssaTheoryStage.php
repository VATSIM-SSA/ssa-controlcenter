<?php

namespace App\Services;

use App\Contracts\DivisionApiContract;
use App\Helpers\TrainingStatus;
use App\Http\Controllers\TrainingActivityController;
use App\Http\Controllers\VatssaTheoryListController;
use App\Http\Middleware\VatssaTrainingFormGuard;
use App\Jobs\VatssaTheoryJob;
use App\Models\Rating;
use App\Models\Training;
use App\Models\TrainingActivity;
use App\Models\TrainingExamination;
use App\Models\TrainingReport;
use App\Models\User;
use App\Models\VatssaRequest;
use App\Models\VatssaTrainingMeta;
use App\Notifications\TrainingCreatedNotification;
use App\Notifications\TrainingPreStatusNotification;
use App\Services\DivisionApi\Adapters\NoOpAdapter;
use App\Services\DivisionApi\Adapters\VatssaExamAdapter;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Validation\ValidationException;

/**
 * VATSSA: the theory stage, wired into upstream from VatssaServiceProvider.
 * See docs-vatssa/theory-stage.md and projects/vatssa-training/CC-THEORY-PIPELINE-SPEC.md.
 */
class VatssaTheoryStage
{
    public static function register(Application $app): void
    {
        TrainingActivityController::$activityTypes[VatssaTheory::ACTIVITY] = true;

        // The exam questions are answered from VATSSA's results, whatever divisionApiEnabled says.
        // Only over the no-op adapter: VATSSA never switches the VATEUD driver on.
        $app->extend(DivisionApiContract::class, fn (DivisionApiContract $inner) => $inner instanceof NoOpAdapter && ! $inner instanceof VatssaExamAdapter ? new VatssaExamAdapter($inner) : $inner);

        // Per request (and per queued job): the wait estimates are read once.
        $app->scoped(VatssaWaitEstimates::class);

        // The training's meta row as a relation, so peek() can keep it on the model for the request.
        Training::resolveRelationUsing('vatssaMeta', fn (Training $t) => $t->hasOne(VatssaTrainingMeta::class, 'training_id'));
        self::gates();
        self::trainingEvents();
        self::mail();
        self::views();

        // ServiceProvider::callAfterResolving, which is protected: run now if already resolved.
        $schedule = function (Schedule $schedule) {
            $schedule->command('vatssa:theory-sync')->everyFifteenMinutes()->withoutOverlapping(30);
            $schedule->command('vatssa:theory-sync --retry-only')->everyFiveMinutes()->withoutOverlapping(10);
            $schedule->command('vatssa:wait-estimates')->dailyAt('03:00');
        };
        $app->afterResolving(Schedule::class, $schedule);
        if ($app->resolved(Schedule::class)) {
            $schedule($app->make(Schedule::class));
        }
    }

    /**
     * VATSSA_THEORY_STAGE: the lock, the gates, the Open order, the solo check and the Discord closure.
     */
    public static function on(): bool
    {
        return (bool) config('vatssa.theory_stage');
    }

    /**
     * VATSSA_THEORY_AUTOMATION, which needs the theory stage: enrolment, status moves, emails.
     */
    public static function automation(): bool
    {
        return self::on() && (bool) config('vatssa.theory_automation');
    }

    private static function gates(): void
    {
        Gate::define('vatssaOverride', fn (User $user, Training $training) => $user->hasPermission('training.override'));

        Gate::before(function (User $user, string $ability, array $arguments) {
            // Our timeline lines hold staff reasons and request messages: the same readers as upstream's
            // internal comments. Also with the stage off, when old lines are still there.
            if ($ability === 'view' && ($arguments[0] ?? null) === TrainingActivity::class
                && ($arguments[1] ?? null) instanceof Training && ($arguments[2] ?? null) === VatssaTheory::ACTIVITY) {
                return $arguments[1]->mentors->contains($user) || $user->hasPermission('training.activities.view', $arguments[1]->area);
            }

            if (! self::on()) {
                return null;
            }

            return null;
        });
    }

    private static function trainingEvents(): void
    {
        Training::created(function (Training $training) {
            // Delayed: upstream attaches the ratings just after this event.
            VatssaTheoryJob::dispatch('created', $training->id)->afterCommit()->delay(now()->addSeconds(20));
        });

    }

    private static function mail(): void
    {
        // Upstream's own "request received" and "pre-training" emails are replaced by the theory flow's.
        Event::listen(NotificationSending::class, function (NotificationSending $event) {
            if ($event->channel === 'mail' && VatssaTheoryStage::automation()
                && ($event->notification instanceof TrainingCreatedNotification || $event->notification instanceof TrainingPreStatusNotification)) {
                return false;
            }
            VatssaEmailLogger::sending($event);
        });
        Event::listen(NotificationSent::class, [VatssaEmailLogger::class, 'sent']);
        Event::listen(MessageSending::class, [VatssaEmailLogger::class, 'replyTo']);
        Event::listen(MessageSent::class, [VatssaEmailLogger::class, 'log']);
    }

    private static function views(): void
    {
        // The training page: everything the VATSSA partials need, worked out once and shared as $vt.
        View::composer('training.show', function ($view) {
            $training = $view->getData()['training'] ?? null;
            if (! $training instanceof Training || ! Auth::check()) {
                return;
            }
            $user = Auth::user();
            $theory = app(VatssaTheory::class);
            $meta = VatssaTrainingMeta::peek($training);
            $requests = collect();
            $can = (object) [
                'update' => $user->can('update', $training),
                'edit' => $user->can('edit', [Training::class, $training]),
                'override' => $user->can('vatssaOverride', $training),
                'queue' => $user->can('vatssaQueueDate', $training),
            ];
            $view->with('vt', (object) [
                'on' => self::on(),
                'meta' => $meta,
                'exams' => $theory->examsFor($training),
                'inTheory' => $theory->inTheoryStage($training),
                'theoryOpen' => $theory->theoryOpen($training),
                'paused' => $meta->isPaused($training),
                'pipeline' => VatssaPipelines::of($training),
                'requests' => collect(),
                'openRequests' => collect(),
                'can' => $can,
                'barShown' => self::on() && ($can->update || $can->edit || $can->override),
            ]);
        });
    }
}
