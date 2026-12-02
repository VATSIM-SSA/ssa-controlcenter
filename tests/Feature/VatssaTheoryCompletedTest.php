<?php

namespace Tests\Feature;

use App\Contracts\DivisionApiContract;
use App\Helpers\TaskStatus;
use App\Helpers\TrainingStatus;
use App\Http\Controllers\TrainingActivityController;
use App\Http\Controllers\VatssaTheoryListController;
use App\Models\Area;
use App\Models\Endorsement;
use App\Models\Position;
use App\Models\Rating;
use App\Models\Task;
use App\Models\Training;
use App\Models\TrainingExamination;
use App\Models\TrainingInterest;
use App\Models\TrainingReport;
use App\Models\User;
use App\Models\VatssaEmailLog;
use App\Models\VatssaQueueDateChange;
use App\Models\VatssaRequest;
use App\Models\VatssaStaffAlert;
use App\Models\VatssaTheoryExam;
use App\Models\VatssaTheoryResult;
use App\Models\VatssaTrainingMeta;
use App\Notifications\TrainingClosedNotification;
use App\Notifications\VatssaTemplatedNotification;
use App\Services\DivisionApi\Adapters\VatssaExamAdapter;
use App\Services\VatssaDiscordGate;
use App\Services\VatssaDiscordState;
use App\Services\VatssaPause;
use App\Services\VatssaPipelines;
use App\Services\VatssaStaffAlerts;
use App\Services\VatssaTheory;
use App\Services\VatssaTheoryFlow;
use App\Services\VatssaTheoryStage;
use App\Services\VatssaTrainingRules;
use App\Tasks\Types\RatingUpgrade;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * VATSSA: the theory stage (docs-vatssa/theory-stage.md). The file keeps its old name:
 * it replaced the hand-set theory mark it used to test.
 */
class VatssaTheoryCompletedTest extends TestCase
{
    use RefreshDatabase;

    private const PUSH = 'test-moodle-push-token-0123456789abcdef';

    private const BOT = 'test-bot-token-0123456789abcdefghijklmnop';

    private Area $area;

    private Rating $rating;

    private Training $training;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config([
            'vatssa.theory_stage' => true,
            'vatssa.theory_automation' => false,
            'vatssa.moodle.push_token' => self::PUSH,
            'vatssa.discord_bot_token' => self::BOT,
        ]);

        $this->area = Area::factory()->create();
        $this->rating = Rating::factory()->create(['vatsim_rating' => 3, 'name' => 'S2']);
        VatssaTheoryExam::create(['rating_id' => $this->rating->id, 'moodle_course_id' => 10, 'moodle_quiz_id' => 100, 'override_group_id' => 7]);
        $this->training = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
    }

    private function trainingFor(User $user, TrainingStatus $status, int $type = 1): Training
    {
        $training = Training::factory()->create(['user_id' => $user->id, 'area_id' => $this->area->id, 'status' => $status->value, 'type' => $type]);
        $training->ratings()->attach($this->rating->id);

        return $training->fresh();
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        // Mentors are per area; every other VATSSA role is global.
        $user->roleAssignments()->create(['role' => $role, 'area_id' => $role === 'mentor' ? $this->area->id : null]);

        return $user;
    }

    private function pushAttempt(int $attemptId, int $number, bool $passed, float $score): TestResponse
    {
        return $this->postJson(route('api.vatssa.moodle.attempt'), [
            'cid' => $this->training->user_id, 'moodle_user_id' => 5, 'quiz_id' => 100, 'attempt_id' => $attemptId,
            'attempt_number' => $number, 'score_percent' => $score, 'passed' => $passed, 'finished_at' => now()->toIso8601String(),
        ], ['X-VATSSA-Token' => self::PUSH]);
    }

    private function passTheory(Training $training): void
    {
        VatssaTrainingMeta::for($training)->forceFill(['theory_state' => VatssaTrainingMeta::PASSED, 'queue_date' => now()->subMonth()])->save();
    }

    #[Test]
    public function a_pass_from_moodle_sets_passed_and_the_queue_date_and_is_repeat_safe(): void
    {
        $this->pushAttempt(1, 1, false, 40)->assertOk()->assertJson(['status' => 'recorded']);
        $this->assertSame(VatssaTrainingMeta::NOT_PASSED, VatssaTrainingMeta::for($this->training)->theory_state);

        $this->pushAttempt(2, 2, true, 84)->assertOk();
        $this->pushAttempt(2, 2, true, 84)->assertOk();

        $meta = VatssaTrainingMeta::for($this->training)->fresh();
        $this->assertSame(VatssaTrainingMeta::PASSED, $meta->theory_state);
        $this->assertNotNull($meta->queue_date);
        $this->assertTrue((bool) $this->training->fresh()->theory_completed);
        $this->assertSame(2, VatssaTheoryResult::count());
        $this->assertDatabaseHas('training_activity', ['training_id' => $this->training->id, 'type' => VatssaTheory::ACTIVITY, 'comment' => 'Theory passed: S2.']);
    }

    #[Test]
    public function the_moodle_endpoints_need_the_token(): void
    {
        $this->postJson(route('api.vatssa.moodle.attempt'), [])->assertUnauthorized();
        $this->postJson(route('api.vatssa.moodle.login'), ['cid' => 1, 'moodle_user_id' => 1], ['X-VATSSA-Token' => 'wrong'])->assertUnauthorized();
    }

    #[Test]
    public function only_the_atm_and_admin_can_override_and_never_the_coordinator(): void
    {
        $coordinator = $this->userWithRole('pipeline-coordinator');
        $this->assertFalse($coordinator->hasPermission('training.override'));
        $this->assertFalse($coordinator->hasPermission('training.theory.manage'));
        $this->assertFalse($coordinator->hasPermission('training.ratings.change'));
        $this->assertFalse($coordinator->hasPermission('training.queue.manage'));

        $payload = ['state' => 'overridden', 'scope' => 'training', 'reason' => 'Passed elsewhere'];
        $this->actingAs($coordinator)->post(route('vatssa.training.theory', $this->training), $payload)->assertForbidden();
        $this->actingAs($this->training->user)->post(route('vatssa.training.theory', $this->training), $payload)->assertForbidden();

        $this->actingAs($this->userWithRole('atc-training-manager'))->post(route('vatssa.training.theory', $this->training), $payload)->assertRedirect();

        $meta = VatssaTrainingMeta::for($this->training)->fresh();
        $this->assertSame(VatssaTrainingMeta::OVERRIDDEN, $meta->theory_state);
        $this->assertSame('training', $meta->override_scope);
        $this->assertSame(0, VatssaTheoryResult::count(), 'A this-training override records no pass.');
    }

    #[Test]
    public function a_permanent_override_counts_for_the_next_training(): void
    {
        $atm = $this->userWithRole('atc-training-manager');
        $this->actingAs($atm)->post(route('vatssa.training.theory', $this->training), ['state' => 'overridden', 'scope' => 'permanent', 'reason' => 'Passed elsewhere']);
        $this->assertTrue(app(VatssaTheory::class)->hasPassed($this->training->user_id, $this->rating->id));

        $this->training->update(['status' => TrainingStatus::CLOSED_BY_STUDENT->value]);
        $next = $this->trainingFor($this->training->user, TrainingStatus::IN_QUEUE);
        app(VatssaTheory::class)->refresh($next);
        $this->assertSame(VatssaTrainingMeta::PASSED, VatssaTrainingMeta::for($next)->theory_state);
    }

    #[Test]
    public function the_solo_check_reads_the_theory_state(): void
    {
        $api = app(DivisionApiContract::class);
        $this->assertInstanceOf(VatssaExamAdapter::class, $api);
        $this->assertFalse($api->userHasPassedTheoryExam($this->training->user, $this->rating));

        app(VatssaTheory::class)->setManual($this->training, VatssaTrainingMeta::OVERRIDDEN, 'training', 'Test', $this->userWithRole('admin'));
        $this->assertTrue($api->userHasPassedTheoryExam($this->training->user, $this->rating));
    }

    #[Test]
    public function the_bot_claims_and_reports_staff_alerts(): void
    {
        $alert = app(VatssaStaffAlerts::class)->raise('test', 'Hello staff');
        $headers = ['Authorization' => 'Bearer ' . self::BOT];

        $this->postJson(route('api.vatssa.staff-alerts.claim'), ['limit' => 10], $headers)->assertOk()->assertJsonPath('alerts.0.message', 'Hello staff');
        $this->postJson(route('api.vatssa.staff-alerts.claim'), [], $headers)->assertOk()->assertJsonCount(0, 'alerts');
        $this->postJson(route('api.vatssa.staff-alerts.result', $alert->id), ['status' => 'sent'], $headers)->assertOk();
        $this->assertSame('sent', $alert->fresh()->state);
        $this->postJson(route('api.vatssa.staff-alerts.claim'), [])->assertUnauthorized();
    }

    #[Test]
    public function a_new_refresh_training_is_enrolled_and_grouped_and_stays_in_queue_on_theory(): void
    {
        config(['vatssa.theory_automation' => true, 'vatssa.moodle.url' => 'http://moodle.test', 'vatssa.moodle.token' => 'token']);
        $calls = [];
        Http::fake(['moodle.test/*' => function (HttpRequest $request) use (&$calls) {
            $calls[] = $request['wsfunction'];

            return match ($request['wsfunction']) {
                'core_user_get_users_by_field' => Http::response([['id' => 55]]),
                'local_vatssa_get_exam_attempts' => Http::response(['attempts' => [], 'attempts_allowed' => 3, 'attempts_used' => 1]),
                default => Http::response(null),
            };
        }]);

        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::IN_QUEUE, type: 2);
        app(VatssaTheoryFlow::class)->created($training);

        $this->assertSame(TrainingStatus::IN_QUEUE, $training->fresh()->status, 'In queue is the theory stage.');
        $this->assertTrue(VatssaTrainingMeta::for($training)->enrolled);
        $this->assertContains('enrol_manual_enrol_users', $calls);
        $this->assertContains('core_group_add_group_members', $calls, 'A refresh goes into the override group.');
        $this->assertContains('local_vatssa_set_user_attempts', $calls);
        Notification::assertSentTo($training->user, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'request_received');
        Notification::assertSentTo($training->user, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'enrolled');
    }

    #[Test]
    public function the_sync_drops_an_attempt_that_moodle_no_longer_has(): void
    {
        $this->pushAttempt(1, 1, false, 40)->assertOk();
        $this->pushAttempt(2, 2, false, 50)->assertOk();
        config(['vatssa.moodle.url' => 'http://moodle.test', 'vatssa.moodle.token' => 'token']);
        Http::fake(['moodle.test/*' => fn (HttpRequest $request) => match ($request['wsfunction']) {
            'core_user_get_users_by_field' => Http::response([['id' => 5]]),
            'local_vatssa_get_exam_attempts' => Http::response(['attempts' => [[
                'attempt_id' => 2, 'attempt_number' => 2, 'score_percent' => 50, 'passed' => false, 'finished_at' => now()->toIso8601String(),
            ]], 'attempts_allowed' => 3, 'attempts_used' => 1]),
            default => Http::response(null),
        }]);

        $this->artisan('vatssa:theory-sync')->assertSuccessful();

        $this->assertNull(VatssaTheoryResult::where('moodle_attempt_id', 1)->first(), 'Gone from Moodle, so gone from CC.');
        $this->assertNotNull(VatssaTheoryResult::where('moodle_attempt_id', 2)->first());
    }

    #[Test]
    public function the_sync_does_nothing_while_the_stage_is_off(): void
    {
        config(['vatssa.theory_stage' => false, 'vatssa.moodle.url' => 'http://moodle.test', 'vatssa.moodle.token' => 'token']);
        Http::fake();
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::IN_QUEUE);

        $this->artisan('vatssa:theory-sync')->assertSuccessful();

        $this->assertNull(VatssaTrainingMeta::find($training->id), 'No meta row, so the backfill still picks the training up.');
        Http::assertNothingSent();
    }

    #[Test]
    public function without_a_moodle_account_the_training_waits_in_queue(): void
    {
        config(['vatssa.theory_automation' => true, 'vatssa.moodle.url' => 'http://moodle.test', 'vatssa.moodle.token' => 'token']);
        Http::fake(['moodle.test/*' => Http::response([])]);

        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::IN_QUEUE);
        app(VatssaTheoryFlow::class)->created($training);

        $this->assertSame(TrainingStatus::IN_QUEUE, $training->fresh()->status);
        $this->assertSame('no_account', VatssaTrainingMeta::for($training)->moodle_sync_state);
        Notification::assertSentTo($training->user, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'request_received');
        Notification::assertNotSentTo($training->user, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'enrolled');
    }

    #[Test]
    public function the_email_log_keeps_the_text_of_training_emails_to_the_student(): void
    {
        // A real notification manager, not the fake from setUp, so mail is actually sent.
        Notification::swap(new ChannelManager($this->app));
        config(['mail.default' => 'array']);

        $this->training->user->notify(new VatssaTemplatedNotification($this->training, 'resumed', ['rating' => 'S2']));
        $log = VatssaEmailLog::where('training_id', $this->training->id)->first();
        $this->assertNotNull($log);
        $this->assertSame('training', $log->category);
        $this->assertStringContainsString('S2 training has resumed', (string) $log->body);
    }

    #[Test]
    public function the_backfill_dry_run_changes_nothing(): void
    {
        DB::table('vatssa_training_meta')->delete();
        $this->artisan('vatssa:theory-backfill --dry-run')->assertSuccessful();
        $this->assertSame(0, VatssaTrainingMeta::count());

        $this->artisan('vatssa:theory-backfill')->assertSuccessful();
        $this->assertSame(VatssaTrainingMeta::NOT_PASSED, VatssaTrainingMeta::find($this->training->id)->theory_state);
    }

    #[Test]
    public function the_backfill_repairs_a_not_passed_row_on_an_active_training(): void
    {
        DB::table('trainings')->where('id', $this->training->id)->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]);
        VatssaTrainingMeta::for($this->training);

        $this->artisan('vatssa:theory-backfill')->assertSuccessful();
        $this->assertSame(VatssaTrainingMeta::OVERRIDDEN, VatssaTrainingMeta::find($this->training->id)->theory_state);
    }

    #[Test]
    public function viewing_a_training_creates_no_theory_row(): void
    {
        DB::table('vatssa_training_meta')->delete();
        $this->actingAs($this->userWithRole('atc-training-manager'))->get(route('training.show', $this->training))->assertOk();
        $this->assertNull(VatssaTrainingMeta::find($this->training->id));
    }

    #[Test]
    public function a_moodle_override_sends_no_enrolment_email(): void
    {
        config(['vatssa.theory_automation' => true]);
        $this->passTheory($this->training);
        VatssaTrainingMeta::for($this->training)->forceFill(['moodle_override_by' => 1, 'moodle_override_reason' => 'x', 'enrolled' => false])->save();
        DB::table('trainings')->where('id', $this->training->id)->update(['status' => TrainingStatus::IN_QUEUE->value]);

        $flow = app(VatssaTheoryFlow::class);
        $flow->retry($this->training->fresh());
        $flow->retry($this->training->fresh());
        $flow->retry($this->training->fresh());

        Notification::assertSentToTimes($this->training->user, VatssaTemplatedNotification::class, 0);
    }

    #[Test]
    public function passing_theory_moves_in_queue_to_pre_training_and_losing_it_moves_back(): void
    {
        $atm = $this->userWithRole('atc-training-manager');
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::IN_QUEUE);
        $theory = app(VatssaTheory::class);

        $theory->setManual($training, VatssaTrainingMeta::OVERRIDDEN, 'permanent', 'passed elsewhere', $atm);
        $this->assertSame(TrainingStatus::PRE_TRAINING, $training->fresh()->status);

        VatssaTheoryResult::where('user_id', $training->user_id)->delete();
        $theory->clearManual($training->fresh(), $atm);
        $this->assertSame(TrainingStatus::IN_QUEUE, $training->fresh()->status);
    }

    private function activeWithMentor(): array
    {
        $mentor = $this->userWithRole('mentor');
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        $this->passTheory($training);
        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]);
        $training->mentors()->attach($mentor->id, ['expire_at' => now()->addYear()]);

        return [$training->fresh(), $mentor];
    }

    #[Test]
    public function the_theory_is_settled_once_the_training_has_a_mentor(): void
    {
        [$training] = $this->activeWithMentor();
        $this->actingAs($this->userWithRole('atc-training-manager'))
            ->post(route('vatssa.training.theory', $training->id), ['state' => 'clear'])->assertSessionHasErrors();
        $this->assertTrue(VatssaTrainingMeta::for($training)->fresh()->theoryDone());

        // A later regrade changes nothing either.
        VatssaTrainingMeta::for($training)->forceFill(['theory_state' => VatssaTrainingMeta::PASSED])->save();
        $this->assertFalse(app(VatssaTheory::class)->refresh($training->fresh()));
        $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $training->fresh()->status);
    }

    #[Test]
    public function the_moodle_card_is_for_staff_not_the_member(): void
    {
        $member = $this->training->user;
        $this->actingAs($member)->get(route('user.show', $member->id))->assertOk()->assertDontSee('Enrolled courses');
        $this->actingAs($this->userWithRole('admin'))->get(route('user.show', $member->id))->assertOk()->assertSee('Enrolled courses');
    }

    private function newS1Training(): array
    {
        config(['app.mode' => 'division', 'app.owner_code' => 'SSA']);
        $s1 = Rating::factory()->create(['vatsim_rating' => 2, 'name' => 'S1']);

        return ['user_id' => User::factory()->create(['division' => 'SSA', 'rating' => 1])->id, 'training_area' => $this->area->id, 'ratings' => [$s1->id], 'type' => 1];
    }

    #[Test]
    public function the_theory_card_shows_the_waiting_list_only_while_it_applies(): void
    {
        $this->actingAs($this->userWithRole('admin'));
        $shown = [
            [TrainingStatus::IN_QUEUE, true], [TrainingStatus::PRE_TRAINING, true],
            [TrainingStatus::ACTIVE_TRAINING, false], [TrainingStatus::AWAITING_EXAM, false], [TrainingStatus::COMPLETED, false],
        ];
        foreach ($shown as [$status, $expected]) {
            $training = $this->trainingFor(User::factory()->create(), $status);
            if ($status !== TrainingStatus::IN_QUEUE) {
                $this->passTheory($training);
            }
            $page = $this->get(route('training.show', $training->id))->assertOk();
            $expected ? $page->assertSee('<dt>Waiting list</dt>', false) : $page->assertDontSee('<dt>Waiting list</dt>', false);
        }
    }

    /** A closed training that still has its old mentor, as trainings closed before the theory stage can. */
    private function closedWithOldMentor(): array
    {
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::COMPLETED);
        $mentor = $this->userWithRole('mentor');
        $training->mentors()->attach($mentor->id, ['expire_at' => now()->addYear()]);

        return [$training, $mentor];
    }

    #[Test]
    public function a_regrade_to_a_pass_counts_and_a_deleted_attempt_stops_counting(): void
    {
        $this->pushAttempt(1, 1, false, 40)->assertOk();
        $this->pushAttempt(1, 1, true, 80)->assertOk();
        $this->assertSame(VatssaTrainingMeta::PASSED, VatssaTrainingMeta::for($this->training)->fresh()->theory_state);

        $this->postJson(route('api.vatssa.moodle.attempt'), [
            'cid' => $this->training->user_id, 'moodle_user_id' => 5, 'quiz_id' => 100, 'attempt_id' => 1,
            'attempt_number' => 1, 'score_percent' => 80, 'passed' => false, 'finished_at' => now()->toIso8601String(), 'deleted' => true,
        ], ['X-VATSSA-Token' => self::PUSH])->assertOk();
        $this->assertSame(0, VatssaTheoryResult::count());
        $this->assertSame(VatssaTrainingMeta::NOT_PASSED, VatssaTrainingMeta::for($this->training)->fresh()->theory_state);
    }

    #[Test]
    public function an_attempt_waiting_for_marking_is_accepted(): void
    {
        $this->postJson(route('api.vatssa.moodle.attempt'), [
            'cid' => $this->training->user_id, 'moodle_user_id' => 5, 'quiz_id' => 100, 'attempt_id' => 7,
            'attempt_number' => 1, 'score_percent' => null, 'passed' => false, 'finished_at' => now()->toIso8601String(),
        ], ['X-VATSSA-Token' => self::PUSH])->assertOk()->assertJson(['status' => 'recorded']);
    }

    #[Test]
    public function a_new_training_without_ratings_yet_does_not_loop_on_a_sync_queue(): void
    {
        $training = Training::factory()->create(['user_id' => User::factory()->create()->id, 'area_id' => $this->area->id, 'status' => TrainingStatus::IN_QUEUE->value]);
        app(VatssaTheoryFlow::class)->created($training);
        app(VatssaTheoryFlow::class)->created($training);
        $this->assertTrue(true, 'Returned instead of re-dispatching itself forever.');
    }
}
