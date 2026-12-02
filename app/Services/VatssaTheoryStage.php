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
        // Per request (and per queued job): the wait estimates are read once.
        $app->scoped(VatssaWaitEstimates::class);

        // The training's meta row as a relation, so peek() can keep it on the model for the request.
        Training::resolveRelationUsing('vatssaMeta', fn (Training $t) => $t->hasOne(VatssaTrainingMeta::class, 'training_id'));
        self::mail();

        // ServiceProvider::callAfterResolving, which is protected: run now if already resolved.
        $schedule = function (Schedule $schedule) {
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
}
