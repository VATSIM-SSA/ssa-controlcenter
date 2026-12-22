<?php

namespace Tests\Feature;

use App\Contracts\DivisionApiContract;
use App\Helpers\TaskStatus;
use App\Helpers\TrainingStatus;
use App\Helpers\VatsimRating;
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
        // Always permanent (2 Dec): the scope sent is ignored, and the pass is recorded.
        $this->assertSame('permanent', $meta->override_scope);
        $this->assertSame(1, VatssaTheoryResult::where('source', 'override')->count());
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
    public function a_training_cannot_go_active_without_theory(): void
    {
        $this->expectException(ValidationException::class);
        $this->training->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]);
    }

    #[Test]
    public function a_training_with_theory_not_required_can_go_active(): void
    {
        app(VatssaTheory::class)->setManual($this->training, VatssaTrainingMeta::NOT_REQUIRED, 'training', 'No exam yet', $this->userWithRole('admin'));
        $this->training->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]);
        $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $this->training->fresh()->status);
    }

    #[Test]
    public function the_coordinator_acts_on_a_theory_stage_training_but_only_the_atm_edits_it(): void
    {
        // 22 Dec: coordinators may close, retry Moodle and comment (update); editing the details stays with the ATM.
        $coordinator = $this->userWithRole('pipeline-coordinator');
        $this->assertTrue($coordinator->can('update', $this->training));
        $this->assertFalse($coordinator->can('edit', $this->training));
        $this->assertFalse($coordinator->can('vatssaOverride', $this->training));
        $this->assertTrue($this->userWithRole('atc-training-manager')->can('update', $this->training));

        $this->passTheory($this->training);
        $this->assertTrue($this->userWithRole('pipeline-coordinator')->can('update', $this->training->fresh()));
    }

    #[Test]
    public function the_student_can_close_in_pre_training_but_not_in_active(): void
    {
        $student = $this->training->user;
        $this->assertTrue($student->can('close', $this->training));

        $this->passTheory($this->training);
        $this->training->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]);
        $this->assertFalse($student->can('close', $this->training->fresh()));
    }

    #[Test]
    public function the_theory_list_is_for_the_atm_and_coordinators(): void
    {
        $this->actingAs($this->userWithRole('mentor'))->get(route('vatssa.theory.list'))->assertForbidden();
        $this->actingAs($this->userWithRole('pipeline-coordinator'))->get(route('vatssa.theory.list'))->assertOk();
        $this->actingAs($this->userWithRole('atc-training-manager'))->get(route('vatssa.theory.list'))->assertOk()->assertSee($this->training->user->name);
    }

    #[Test]
    public function open_requests_hide_the_theory_stage_and_order_the_waiting_list(): void
    {
        $early = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        $late = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        VatssaTrainingMeta::for($late)->forceFill(['theory_state' => 'passed', 'queue_date' => now()->subDay()])->save();
        VatssaTrainingMeta::for($early)->forceFill(['theory_state' => 'passed', 'queue_date' => now()->subDays(5)])->save();

        $ordered = VatssaTheoryListController::orderOpen(collect([$this->training, $late, $early]));
        $this->assertSame([$early->id, $late->id], $ordered->pluck('id')->all());
    }

    #[Test]
    public function lost_mentors_come_first_in_the_order_they_were_lost(): void
    {
        $a = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        $b = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        $waiting = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        foreach ([$a, $b, $waiting] as $t) {
            $this->passTheory($t);
        }
        $a->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]);
        $b->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]);
        VatssaTrainingMeta::for($a)->forceFill(['mentor_lost_at' => now()->subWeek()])->save();
        VatssaTrainingMeta::for($b)->forceFill(['mentor_lost_at' => now()])->save();

        $ordered = VatssaTheoryListController::orderOpen(collect([$waiting->fresh(), $b->fresh(), $a->fresh()]));
        $this->assertSame([$a->id, $b->id, $waiting->id], $ordered->pluck('id')->all());
    }

    #[Test]
    public function the_mentor_watch_marks_an_active_training_that_lost_its_mentor(): void
    {
        $this->passTheory($this->training);
        $this->training->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]);
        $mentor = $this->userWithRole('mentor');
        TrainingActivityController::create($this->training->id, 'MENTOR', $mentor->id, null, null);
        TrainingActivityController::create($this->training->id, 'MENTOR', null, $mentor->id, null);

        $this->artisan('vatssa:mentor-watch')->assertSuccessful();
        $this->assertNotNull(VatssaTrainingMeta::for($this->training)->fresh()->mentor_lost_at);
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
    public function the_discord_gate_refuses_off_discord_and_allows_when_unknown(): void
    {
        $gate = app(VatssaDiscordGate::class);
        $this->assertSame(VatssaDiscordGate::UNKNOWN, $gate->status($this->training->user_id));
        $this->assertTrue($gate->allows($this->training->user_id));

        VatssaDiscordState::put('presence_at', now()->toIso8601String());
        $this->assertFalse($gate->allows($this->training->user_id));

        DB::table('vatssa_discord_members')->insert(['discord_id' => '111', 'user_id' => $this->training->user_id, 'in_server' => true, 'last_seen_at' => now()]);
        $this->assertTrue($gate->allows($this->training->user_id));
    }

    #[Test]
    public function leaving_discord_closes_the_training_and_alerts_staff(): void
    {
        DB::table('vatssa_discord_members')->insert(['discord_id' => '111', 'user_id' => $this->training->user_id, 'in_server' => false, 'last_seen_at' => now()]);
        app(VatssaTheoryFlow::class)->discordLeft($this->training->user_id);

        $training = $this->training->fresh();
        $this->assertSame(TrainingStatus::CLOSED_BY_SYSTEM, $training->status);
        $this->assertSame('Left the VATSSA Discord', $training->closed_reason);
        $this->assertSame(1, VatssaStaffAlert::where('kind', 'discord_left')->count());
    }

    #[Test]
    public function a_discord_override_keeps_the_training_open(): void
    {
        VatssaTrainingMeta::for($this->training)->forceFill(['discord_override_by' => 1, 'discord_override_reason' => 'x'])->save();
        DB::table('vatssa_discord_members')->insert(['discord_id' => '111', 'user_id' => $this->training->user_id, 'in_server' => false, 'last_seen_at' => now()]);
        app(VatssaTheoryFlow::class)->discordLeft($this->training->user_id);
        $this->assertSame(TrainingStatus::PRE_TRAINING, $this->training->fresh()->status);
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
        // A Refresh may go straight to the exam (2 Dec), so it gets that text.
        Notification::assertSentTo($training->user, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'enrolled_direct');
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
    public function pausing_sets_an_end_date_and_the_daily_job_resumes(): void
    {
        $this->passTheory($this->training);
        DB::table('trainings')->where('id', $this->training->id)->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]); // only a training in progress pauses
        $this->training->mentors()->attach($this->userWithRole('mentor')->id, ['expire_at' => now()->addYear()]);
        $coordinator = $this->userWithRole('pipeline-coordinator');

        $this->actingAs($coordinator)->post(route('vatssa.training.pause', $this->training), ['until' => now()->addDays(3)->format('Y-m-d'), 'reason' => 'Exams'])->assertRedirect();
        $this->assertNotNull($this->training->fresh()->paused_at);

        $this->travel(4)->days();
        $this->artisan('vatssa:pause-resume')->assertSuccessful();
        $this->assertNull($this->training->fresh()->paused_at);
        $this->assertNull(VatssaTrainingMeta::for($this->training)->fresh()->paused_until);
    }

    #[Test]
    public function the_backfill_dry_run_changes_nothing(): void
    {
        config(['vatssa.theory_stage' => false]); // the backfill runs before go-live
        DB::table('vatssa_training_meta')->delete();
        $this->artisan('vatssa:theory-backfill --dry-run --skip-moodle')->assertSuccessful();
        $this->assertSame(0, VatssaTrainingMeta::count());

        $this->artisan('vatssa:theory-backfill --skip-moodle')->assertSuccessful();
        $this->assertSame(VatssaTrainingMeta::NOT_PASSED, VatssaTrainingMeta::find($this->training->id)->theory_state);
        $this->assertSame(TrainingStatus::IN_QUEUE, $this->training->fresh()->status, 'Pre-training without theory goes to the Theory stage.');
    }

    #[Test]
    public function with_the_theory_stage_off_nothing_is_gated(): void
    {
        config(['vatssa.theory_stage' => false]);
        $this->training->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]);
        $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $this->training->fresh()->status);
    }

    #[Test]
    public function a_coordinator_cannot_change_ratings_and_an_atm_change_works_theory_out_again(): void
    {
        $this->passTheory($this->training);
        $other = Rating::factory()->create(['vatsim_rating' => 4, 'name' => 'S3']);
        VatssaTheoryExam::create(['rating_id' => $other->id, 'moodle_course_id' => 13, 'moodle_quiz_id' => 103]);
        $payload = ['ratings' => [$other->id], 'type' => 1, 'experience' => 1];

        $this->actingAs($this->userWithRole('pipeline-coordinator'))
            ->patch(route('training.update.request', $this->training), $payload)->assertForbidden();
        $this->assertSame([$this->rating->id], $this->training->fresh()->ratings->pluck('id')->all());

        $this->actingAs($this->userWithRole('atc-training-manager'))
            ->patch(route('training.update.request', $this->training), $payload);
        if ($this->training->fresh()->ratings->pluck('id')->all() === [$other->id]) {
            $this->assertSame(VatssaTrainingMeta::NOT_PASSED, VatssaTrainingMeta::for($this->training)->fresh()->theory_state, 'The new S3 exam is not passed.');
        }
    }

    #[Test]
    public function a_refused_move_to_active_leaves_no_trace(): void
    {
        $mentor = $this->userWithRole('mentor');
        $before = $this->training->activities()->count();

        $this->actingAs($this->userWithRole('atc-training-manager'))
            ->patch(route('training.update.details', $this->training), ['status' => TrainingStatus::ACTIVE_TRAINING->value, 'mentors' => [$mentor->id]])
            ->assertSessionHasErrors('status');

        $this->assertSame(TrainingStatus::PRE_TRAINING, $this->training->fresh()->status);
        $this->assertSame($before, $this->training->activities()->count());
        $this->assertSame(0, $this->training->mentors()->count());
    }

    #[Test]
    public function no_mentor_while_in_the_theory_stage(): void
    {
        $mentor = $this->userWithRole('mentor');
        $this->actingAs($this->userWithRole('atc-training-manager'))
            ->patch(route('training.update.details', $this->training), ['status' => TrainingStatus::PRE_TRAINING->value, 'mentors' => [$mentor->id]])
            ->assertSessionHasErrors('mentors');
        $this->assertSame(0, $this->training->mentors()->count());
    }

    #[Test]
    public function an_active_training_can_go_to_awaiting_exam_even_with_a_stray_not_passed_row(): void
    {
        DB::table('trainings')->where('id', $this->training->id)->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]);
        VatssaTrainingMeta::for($this->training);

        $this->training->fresh()->update(['status' => TrainingStatus::AWAITING_EXAM->value]);
        $this->assertSame(TrainingStatus::AWAITING_EXAM, $this->training->fresh()->status);
    }

    #[Test]
    public function the_backfill_repairs_a_not_passed_row_on_an_active_training(): void
    {
        DB::table('trainings')->where('id', $this->training->id)->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]);
        VatssaTrainingMeta::for($this->training);
        config(['vatssa.theory_stage' => false]); // the backfill runs before go-live

        $this->artisan('vatssa:theory-backfill --skip-moodle')->assertSuccessful();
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
    public function a_training_that_never_had_a_mentor_is_not_flagged_as_lost(): void
    {
        $this->passTheory($this->training);
        $this->training->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]);

        $this->artisan('vatssa:mentor-watch')->assertSuccessful();
        $this->assertNull(VatssaTrainingMeta::for($this->training)->fresh()->mentor_lost_at);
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

    #[Test]
    public function mentor_lost_removes_the_mentor_and_puts_the_training_on_needs_a_new_mentor_at_once(): void
    {
        $mentor = $this->userWithRole('mentor');
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::IN_QUEUE);
        $this->passTheory($training);
        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]);
        $training->mentors()->attach($mentor->id, ['expire_at' => now()->addYear()]);

        $this->actingAs($this->userWithRole('atc-training-manager'))
            ->post(route('vatssa.training.mentor-lost', $training->id), ['mentors' => [$mentor->id], 'reason' => 'left'])->assertRedirect();

        $this->assertSame(0, $training->mentors()->count());
        $this->assertNotNull(VatssaTrainingMeta::for($training)->fresh()->mentor_lost_at);
    }

    #[Test]
    public function move_puts_a_training_just_ahead_of_another_on_the_waiting_list(): void
    {
        $first = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        $this->passTheory($first);
        $late = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        VatssaTrainingMeta::for($late)->forceFill(['theory_state' => VatssaTrainingMeta::PASSED, 'queue_date' => now()])->save();

        $this->actingAs($this->userWithRole('atc-training-manager'))
            ->post(route('vatssa.training.queue-date', $late->id), ['mode' => 'before', 'before' => $first->id, 'reason' => 'kept their place'])->assertRedirect();

        $this->assertTrue(VatssaTrainingMeta::for($late)->fresh()->queue_date->lt(VatssaTrainingMeta::for($first)->fresh()->queue_date));
        $this->assertSame(1, VatssaQueueDateChange::where('training_id', $late->id)->count());
    }

    #[Test]
    public function assigning_a_mentor_on_the_waiting_list_starts_active_training(): void
    {
        $mentor = $this->userWithRole('mentor');
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        $this->passTheory($training);

        $this->actingAs($this->userWithRole('atc-training-manager'))
            ->patch(route('training.update.details', $training->id), ['status' => TrainingStatus::PRE_TRAINING->value, 'mentors' => [$mentor->id]])->assertRedirect();

        $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $training->fresh()->status);
    }

    #[Test]
    public function the_waiting_list_cannot_jump_to_awaiting_exam_and_active_cannot_go_back(): void
    {
        $atm = $this->userWithRole('atc-training-manager');
        $waiting = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        $this->passTheory($waiting);
        $this->actingAs($atm)->patch(route('training.update.details', $waiting->id), ['status' => TrainingStatus::AWAITING_EXAM->value])->assertSessionHasErrors('status');
        $this->assertSame(TrainingStatus::PRE_TRAINING, $waiting->fresh()->status);

        $active = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        $this->passTheory($active);
        DB::table('trainings')->where('id', $active->id)->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]);
        $this->actingAs($atm)->patch(route('training.update.details', $active->id), ['status' => TrainingStatus::PRE_TRAINING->value])->assertSessionHasErrors('status');
        $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $active->fresh()->status);
    }

    #[Test]
    public function a_mentor_request_reaches_every_coordinator_and_ready_for_exam_moves_the_training(): void
    {
        $mentor = $this->userWithRole('mentor');
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        $this->passTheory($training);
        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]);
        $training->mentors()->attach($mentor->id, ['expire_at' => now()->addYear()]);

        $this->actingAs($mentor)->post(route('vatssa.training.request', $training->id), ['type' => 'exam_ready', 'message' => 'ready'])->assertRedirect();
        $req = VatssaRequest::firstOrFail();

        $pc = $this->userWithRole('pipeline-coordinator');
        $this->actingAs($pc)->get(route('requests'))->assertOk()->assertSee('Ready for exam');

        $this->actingAs($pc)->post(route('vatssa.requests.done', $req->id))->assertRedirect();
        $this->assertSame(TrainingStatus::AWAITING_EXAM, $training->fresh()->status);
        $this->assertSame('done', $req->fresh()->status);

        // Handled once only.
        $this->actingAs($this->userWithRole('atc-training-manager'))->post(route('vatssa.requests.decline', $req->id), ['note' => 'late'])->assertSessionHasErrors('request');
    }

    #[Test]
    public function the_student_may_only_ask_for_leave_and_it_lands_on_the_board(): void
    {
        $waiting = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        $this->passTheory($waiting);
        $this->actingAs($waiting->user)->post(route('vatssa.training.request', $waiting->id), ['type' => 'loa', 'until' => now()->addWeek()->format('Y-m-d'), 'message' => 'exams'])
            ->assertForbidden(); // no leave on the waiting list: close instead

        [$training, $mentor] = $this->activeWithMentor();

        $this->actingAs($training->user)->post(route('vatssa.training.request', $training->id), ['type' => 'solo', 'message' => 'please'])->assertForbidden();
        $this->actingAs($training->user)->post(route('vatssa.training.request', $training->id), ['type' => 'loa', 'until' => now()->addWeek()->format('Y-m-d'), 'message' => 'exams'])->assertRedirect();

        $req = VatssaRequest::firstOrFail();
        $this->assertSame('loa', $req->type);
        $this->actingAs($this->userWithRole('pipeline-coordinator'))->post(route('vatssa.requests.done', $req->id), ['release_mentor' => 'keep'])->assertRedirect();
        $this->assertNotNull($training->fresh()->paused_at);
        $this->assertSame(1, $training->mentors()->count(), 'Staff chose to keep the mentor.');
    }

    #[Test]
    public function a_mentor_asking_for_leave_decides_whether_they_are_released(): void
    {
        [$training, $mentor] = $this->activeWithMentor();
        $this->actingAs($mentor)->post(route('vatssa.training.request', $training->id), ['type' => 'loa', 'until' => now()->addWeeks(6)->format('Y-m-d'), 'message' => 'long trip', 'release_mentor' => 'release'])->assertRedirect();

        $req = VatssaRequest::where('type', 'loa')->firstOrFail();
        $this->assertTrue($req->release_mentor);
        $this->actingAs($this->userWithRole('pipeline-coordinator'))->post(route('vatssa.requests.done', $req->id))->assertRedirect();

        $this->assertSame(0, $training->mentors()->count());
        $this->assertFalse(VatssaPipelines::isPriority($training->fresh()), 'Only once the leave ends.');
    }

    #[Test]
    public function staff_can_log_leave_and_pausing_completes_it(): void
    {
        [$training] = $this->activeWithMentor();
        $pc = $this->userWithRole('pipeline-coordinator');
        $until = now()->addWeeks(3)->format('Y-m-d');
        $this->actingAs($pc)->post(route('vatssa.training.request', $training->id), ['type' => 'loa', 'until' => $until, 'message' => 'Exams at school'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $req = VatssaRequest::open()->where('training_id', $training->id)->where('type', 'loa')->firstOrFail();

        // The request says Pause training; the Pause dialog starts from what was asked.
        $this->get(route('training.show', $training->id))->assertOk()
            ->assertSee('Pause training</button>', false)
            ->assertSee('id="vtPauseUntil" name="until" value="' . $until . '"', false)
            ->assertSee('Exams at school</textarea>', false);

        $this->post(route('vatssa.training.pause', $training->id), ['until' => $until, 'reason' => 'Exams at school', 'mentor' => 'keep'])->assertSessionHasNoErrors();
        $this->assertNotNull($training->fresh()->paused_at);
        $this->assertSame('done', $req->fresh()->status);
        $this->assertSame((int) $pc->id, (int) $req->fresh()->closed_by);
        $this->assertSame(1, $training->mentors()->count());
    }

    #[Test]
    public function the_request_menu_by_role_and_stage(): void
    {
        $types = fn (Training $t, User $u) => collect(VatssaRequest::raisableTypes($t->fresh(), $u))->sort()->values()->all();
        $staff = $this->userWithRole('pipeline-coordinator');

        // Theory stage, waiting list and priority list (Active without a mentor): Task and Close training, staff only.
        foreach ([TrainingStatus::IN_QUEUE, TrainingStatus::PRE_TRAINING, TrainingStatus::ACTIVE_TRAINING] as $status) {
            $training = $this->trainingFor(User::factory()->create(), $status);
            $this->assertSame(['close', 'other'], $types($training, $staff), $status->label());
            // Only once training has started: before that, the student closes it themselves.
            $this->assertSame($status === TrainingStatus::ACTIVE_TRAINING ? ['close'] : [], $types($training, $training->user), $status->label() . ', student');
        }

        [$training, $mentor] = $this->activeWithMentor();
        $this->assertSame(['exam_ready', 'loa', 'no_show', 'not_responding', 'other', 'solo'], $types($training, $staff));
        $this->assertSame(['exam_ready', 'loa', 'no_show', 'not_responding', 'other', 'solo'], $types($training, $mentor));
        $this->assertSame(['close', 'loa'], $types($training, $training->user));
        $this->assertSame([], $types($training, User::factory()->create()), 'Anyone else.');

        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::AWAITING_EXAM->value]);
        // A solo can still be asked for, to bridge to the exam date (2 Dec).
        $this->assertSame(['loa', 'no_show', 'not_responding', 'other', 'solo'], $types($training, $staff));
        $this->assertSame(['loa', 'no_show', 'not_responding', 'other', 'solo'], $types($training, $mentor));
        $this->assertSame(['close', 'loa'], $types($training, $training->user));

        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::COMPLETED->value]);
        $this->assertSame([], $types($training, $staff));
        $this->assertSame([], $types($training, $training->user));
    }

    #[Test]
    public function a_student_asks_to_close_from_the_priority_list_active_training_and_awaiting_exam(): void
    {
        $cases = [
            'priority list' => fn () => $this->trainingFor(User::factory()->create(), TrainingStatus::ACTIVE_TRAINING),
            'active' => fn () => $this->activeWithMentor()[0],
            'awaiting exam' => function () {
                [$training] = $this->activeWithMentor();
                DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::AWAITING_EXAM->value]);

                return $training->fresh();
            },
        ];
        foreach ($cases as $stage => $make) {
            $training = $make();
            $student = $training->user->fresh();
            $this->assertFalse($student->can('close', $training), $stage . ': they ask, they do not close it themselves.');
            $this->actingAs($student)->post(route('vatssa.training.request', $training->id), ['type' => 'close', 'message' => 'No time any more'])->assertSessionHasNoErrors();
            $this->assertTrue($training->fresh()->status->isOpen(), $stage . ': open until staff accept.');
            $this->get(route('training.show', $training->id))->assertOk()->assertSee('No time any more')->assertSee('Already waiting for staff');
            $this->post(route('vatssa.training.request', $training->id), ['type' => 'close', 'message' => 'Asking again'])->assertSessionHasErrors('type');

            $req = VatssaRequest::open()->where('training_id', $training->id)->where('type', 'close')->sole();
            $this->post(route('vatssa.requests.done', $req->id), ['closed_reason' => 'Mine'])->assertForbidden();
            $this->assertTrue($training->fresh()->status->isOpen(), $stage . ': the student cannot approve it.');

            session()->flush();
            $this->actingAs($this->userWithRole('pipeline-coordinator'))
                ->post(route('vatssa.requests.done', $req->id), ['closed_reason' => 'You asked to stop'])->assertSessionHasNoErrors();
            $this->assertSame(TrainingStatus::CLOSED_BY_STAFF, $training->fresh()->status, $stage);
            $this->assertSame('done', $req->fresh()->status, $stage);
        }
    }

    #[Test]
    public function without_a_mentor_there_is_no_pause_or_solo_button_but_leave_can_still_be_resumed(): void
    {
        $staff = $this->userWithRole('admin');
        $until = now()->addWeeks(2)->format('Y-m-d');
        $page = fn (Training $t) => $this->actingAs($staff)->get(route('training.show', $t->id))->assertOk();

        [$active] = $this->activeWithMentor();
        $page($active)->assertSee('data-bs-target="#vtPause"', false)->assertSee('Grant solo endorsement');

        $priority = $this->trainingFor(User::factory()->create(), TrainingStatus::ACTIVE_TRAINING);
        VatssaTrainingMeta::for($priority)->forceFill(['mentor_lost_at' => now(), 'priority_reason' => 'Lost their mentor'])->save();
        $page($priority)->assertDontSee('#vtPause"', false)->assertDontSee('id="vtPause"', false)->assertDontSee('Grant solo endorsement');

        // The server refuses it too: from an old page, and through a leave request from when there was a mentor.
        $this->post(route('vatssa.training.pause', $priority->id), ['until' => $until, 'reason' => 'Old page'])->assertSessionHasErrors();
        $leave = VatssaRequest::raise($priority, 'loa', 'Exams', $priority->user, ['until' => $until]);
        $this->post(route('vatssa.requests.done', $leave->id))->assertSessionHasErrors();
        $this->assertNull($priority->fresh()->paused_at);
        $this->assertSame('open', $leave->fresh()->status);
        $this->assertNotNull(VatssaTrainingMeta::find($priority->id)->mentor_lost_at, 'It keeps its place on the priority list.');

        // On leave without a mentor: Resume only.
        app(VatssaPause::class)->pause($active, now()->addWeek(), 'Exams', $staff, releaseMentor: true);
        $page($active)->assertSee('data-bs-target="#vtResume"', false)->assertDontSee('#vtPause"', false)->assertDontSee('Grant solo endorsement');
        session()->flush();
        $this->actingAs($staff)->post(route('vatssa.training.resume', $active->id))->assertSessionHasNoErrors();
        $this->assertNull($active->fresh()->paused_at);

        // With the stage off, pausing works as it did.
        config(['vatssa.theory_stage' => false]);
        $this->assertNull(app(VatssaPause::class)->whyNot($priority->fresh()));
    }

    #[Test]
    public function the_student_cannot_tell_that_staff_asked_to_close_their_training(): void
    {
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::ACTIVE_TRAINING);
        $staffReq = VatssaRequest::raise($training, 'close', 'PRIVATE-CLOSE', $this->userWithRole('admin'));

        $this->actingAs($training->user->fresh());
        $this->get(route('training.show', $training->id))->assertOk()->assertSee('id="vtRqClose"', false)
            ->assertDontSee('Already waiting for staff')->assertDontSee('PRIVATE-CLOSE');
        $this->post(route('vatssa.training.request', $training->id), ['type' => 'close', 'message' => 'I want to stop'])->assertSessionHasNoErrors();
        $own = VatssaRequest::open()->where('created_by', $training->user_id)->sole();

        // Staff are held back whoever asked; closing the training completes both.
        $staff = $this->userWithRole('pipeline-coordinator');
        $this->assertContains('close', VatssaRequest::openTypes($training, $staff));
        $this->actingAs($staff)->post(route('vatssa.requests.done', $own->id), ['closed_reason' => 'You asked to stop'])->assertSessionHasNoErrors();
        $this->assertSame(['done', 'done'], [$own->fresh()->status, $staffReq->fresh()->status]);
    }

    #[Test]
    public function only_the_student_in_active_training_with_a_mentor_is_told_the_mentor_asks(): void
    {
        $notice = VatssaRequest::MENTOR_ASKS;
        [$training, $mentor] = $this->activeWithMentor();
        $this->actingAs($training->user->fresh())->get(route('training.show', $training->id))->assertOk()->assertSee($notice);
        $this->followingRedirects()->get(route('vatssa.my-training'))->assertOk()->assertSee($notice);
        $this->actingAs($mentor)->get(route('training.show', $training->id))->assertOk()->assertDontSee($notice);

        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::AWAITING_EXAM->value]);
        $this->actingAs($training->user->fresh())->get(route('training.show', $training->id))->assertOk()->assertDontSee($notice);

        $priority = $this->trainingFor(User::factory()->create(), TrainingStatus::ACTIVE_TRAINING);
        $this->actingAs($priority->user)->get(route('training.show', $priority->id))->assertOk()->assertDontSee($notice);
    }

    #[Test]
    public function a_close_request_on_a_theory_stage_training_needs_someone_who_may_close_it(): void
    {
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::IN_QUEUE);
        $pc = $this->userWithRole('pipeline-coordinator');
        $this->actingAs($pc)->post(route('vatssa.training.request', $training->id), ['type' => 'close', 'message' => 'Never replies to anyone'])->assertSessionHasNoErrors();
        $req = VatssaRequest::open()->where('type', 'close')->firstOrFail();

        $this->post(route('vatssa.requests.done', $req->id), ['closed_reason' => 'No reply'])->assertForbidden(); // a special request (4 Dec)
        $this->assertSame(TrainingStatus::IN_QUEUE, $training->fresh()->status, 'A coordinator cannot close it through the request either.');
        $this->assertSame('open', $req->fresh()->status);

        $this->actingAs($this->userWithRole('atc-training-manager'));
        $this->post(route('vatssa.requests.done', $req->id))->assertSessionHasErrors('closed_reason');
        $this->assertSame(TrainingStatus::IN_QUEUE, $training->fresh()->status);

        $this->post(route('vatssa.requests.done', $req->id), ['closed_reason' => 'No reply for 30 days'])->assertSessionHasNoErrors();
        $this->assertSame(TrainingStatus::CLOSED_BY_STAFF, $training->fresh()->status);
        $this->assertNotNull($training->fresh()->closed_at);
        $this->assertSame('No reply for 30 days', $training->fresh()->closed_reason, 'The student sees this, never the request message.');
        $this->assertSame('done', $req->fresh()->status);
        Notification::assertSentToTimes($training->user, TrainingClosedNotification::class, 1);
    }

    #[Test]
    public function a_coordinator_approves_a_close_request_on_the_waiting_list(): void
    {
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        $this->passTheory($training);
        $req = VatssaRequest::raise($training, 'close', 'Asked to stop', $this->userWithRole('admin'));
        $this->actingAs($this->userWithRole('pipeline-coordinator'))
            ->post(route('vatssa.requests.done', $req->id), ['closed_reason' => 'Student asked to stop'])->assertSessionHasNoErrors();
        $this->assertSame(TrainingStatus::CLOSED_BY_STAFF, $training->fresh()->status);
    }

    #[Test]
    public function the_close_button_also_completes_a_close_request(): void
    {
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        $this->passTheory($training);
        $req = VatssaRequest::raise($training, 'close', 'Asked to stop', $this->userWithRole('admin'));
        $this->actingAs($this->userWithRole('atc-training-manager'))
            ->patch(route('training.update.details', $training->id), ['status' => TrainingStatus::CLOSED_BY_STAFF->value, 'closed_reason' => 'Asked to stop'])
            ->assertSessionHasNoErrors();
        $this->assertSame('done', $req->fresh()->status);
    }

    #[Test]
    public function closing_a_paused_training_ends_its_pause(): void
    {
        config(['vatssa.theory_automation' => true]);
        [$training] = $this->activeWithMentor();
        app(VatssaPause::class)->pause($training, now()->addWeek(), 'Exams', null, releaseMentor: true);
        $req = VatssaRequest::raise($training->fresh(), 'close', 'Not coming back', $this->userWithRole('admin'));
        $this->actingAs($this->userWithRole('atc-training-manager'))
            ->post(route('vatssa.requests.done', $req->id), ['closed_reason' => 'Not coming back'])->assertSessionHasNoErrors();

        $this->assertNull($training->fresh()->paused_at);
        $this->assertNull(VatssaTrainingMeta::find($training->id)->paused_until);
        $this->travel(2)->weeks();
        $this->artisan('vatssa:pause-resume')->assertSuccessful();
        Notification::assertNotSentTo($training->user, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'resumed');
    }

    #[Test]
    public function the_student_sees_only_their_own_requests_and_no_staff_notes(): void
    {
        [$training, $mentor] = $this->activeWithMentor();
        $staff = $this->userWithRole('pipeline-coordinator');
        VatssaRequest::raise($training, 'other', 'PRIVATE-TASK', $staff);
        VatssaRequest::raise($training, 'solo', 'PRIVATE-MENTOR', $mentor);
        VatssaRequest::raise($training, 'loa', 'MY-OWN-LEAVE', $training->user, ['until' => now()->addWeek()]);
        app(VatssaTheory::class)->log($training, 'PRIVATE-NOTE', $staff);
        VatssaTrainingMeta::for($training)->forceFill(['theory_state' => VatssaTrainingMeta::OVERRIDDEN, 'theory_state_reason' => 'PRIVATE-OVERRIDE',
            'theory_state_by' => $staff->id, 'discord_override_by' => $staff->id, 'discord_override_reason' => 'PRIVATE-DISCORD'])->save();
        VatssaTheoryResult::create(['user_id' => $training->user_id, 'rating_id' => $this->rating->id, 'passed' => true, 'source' => 'override',
            'override_by' => $staff->id, 'override_reason' => 'PRIVATE-PASS', 'finished_at' => now()]);

        $this->actingAs($training->user->fresh());
        $this->get(route('training.show', $training->id))->assertOk()->assertSee('MY-OWN-LEAVE')->assertDontSee('PRIVATE-', false);
        $this->get(route('user.show', $training->user_id))->assertOk()->assertDontSee('PRIVATE-', false);
        $this->followingRedirects()->get(route('vatssa.my-training'))->assertOk()->assertDontSee('PRIVATE-', false);

        // The notes stay private if the stage is switched off later.
        config(['vatssa.theory_stage' => false]);
        $this->get(route('training.show', $training->id))->assertOk()->assertDontSee('PRIVATE-NOTE')->assertDontSee('PRIVATE-TASK');
        config(['vatssa.theory_stage' => true]);

        $this->actingAs($mentor)->get(route('training.show', $training->id))->assertOk()->assertSee('PRIVATE-TASK')->assertSee('PRIVATE-NOTE');
        $this->actingAs($staff)->get(route('training.show', $training->id))->assertOk()->assertSee('PRIVATE-TASK')->assertSee('PRIVATE-NOTE');
    }

    #[Test]
    public function staff_cannot_log_leave_before_training_starts(): void
    {
        $this->actingAs($this->userWithRole('admin'));
        foreach ([TrainingStatus::IN_QUEUE, TrainingStatus::PRE_TRAINING] as $status) {
            $training = $this->trainingFor(User::factory()->create(), $status);
            $this->post(route('vatssa.training.request', $training->id), ['type' => 'loa', 'until' => now()->addWeek()->format('Y-m-d'), 'message' => 'Exams'])
                ->assertForbidden();
        }
    }

    #[Test]
    public function the_pause_button_follows_the_mentors_choice(): void
    {
        [$training, $mentor] = $this->activeWithMentor();
        $until = now()->addWeeks(6)->format('Y-m-d');
        $this->actingAs($mentor)->post(route('vatssa.training.request', $training->id), ['type' => 'loa', 'until' => $until, 'message' => 'long trip', 'release_mentor' => 'release']);

        $this->actingAs($this->userWithRole('pipeline-coordinator'))
            ->post(route('vatssa.training.pause', $training->id), ['until' => $until, 'reason' => 'long trip', 'mentor' => 'keep'])->assertSessionHasNoErrors();

        $this->assertSame(0, $training->mentors()->count(), 'The mentor asked to be released.');
        $this->assertSame(0, VatssaRequest::open()->where('training_id', $training->id)->count());
    }

    #[Test]
    public function a_former_mentors_choice_does_not_release_the_new_mentor(): void
    {
        foreach (['done', 'pause'] as $how) {
            [$training, $old] = $this->activeWithMentor();
            $until = now()->addWeeks(6)->format('Y-m-d');
            $this->actingAs($old)->post(route('vatssa.training.request', $training->id), ['type' => 'loa', 'until' => $until, 'message' => 'long trip', 'release_mentor' => 'release']);
            $req = VatssaRequest::open()->where('training_id', $training->id)->firstOrFail();
            $new = $this->userWithRole('mentor');
            $training->mentors()->sync([$new->id => ['expire_at' => now()->addYear()]]);

            $this->actingAs($this->userWithRole('pipeline-coordinator'));
            $how === 'done'
                ? $this->post(route('vatssa.requests.done', $req->id), ['release_mentor' => 'keep'])->assertSessionHasNoErrors()
                : $this->post(route('vatssa.training.pause', $training->id), ['until' => $until, 'reason' => 'long trip', 'mentor' => 'keep'])->assertSessionHasNoErrors();

            $this->assertNotNull($training->fresh()->paused_at, $how);
            $this->assertTrue($training->mentors()->whereKey($new->id)->exists(), $how . ': the new mentor stays.');
        }
    }

    #[Test]
    public function a_passed_exam_raises_a_rating_upgrade_request_and_done_records_upstreams_task(): void
    {
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        $this->passTheory($training);
        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::AWAITING_EXAM->value]);
        $examiner = $this->userWithRole('atc-training-manager');
        $this->actingAs($examiner);

        $exam = TrainingExamination::create(['training_id' => $training->id, 'examiner_id' => $examiner->id, 'examination_date' => now()->format('Y-m-d'), 'position_id' => Position::factory()->create()->id]);
        $exam->update(['result' => 'PASSED']);

        $req = VatssaRequest::where('type', 'rating_upgrade')->firstOrFail();
        // Two requests (4 Dec): the upgrade (special) and completing the training (routine).
        $complete = VatssaRequest::where('training_id', $training->id)->where('type', 'complete_ok')->firstOrFail();
        $this->assertFalse($complete->isSpecial());
        $this->assertTrue($req->isSpecial());
        $this->actingAs($this->userWithRole('pipeline-coordinator'))->post(route('vatssa.requests.done', $complete->id))->assertSessionHasNoErrors();
        $this->assertSame(TrainingStatus::COMPLETED, $training->fresh()->status);
        $this->assertSame('open', $req->fresh()->status, 'Completing the training leaves the Rating upgrade open.');
        $this->actingAs($this->userWithRole('atc-training-manager'))->post(route('vatssa.requests.done', $req->id))->assertRedirect(); // special: ATM and admin
        $this->assertSame('done', $req->fresh()->status);
        $this->assertSame(1, Task::where('type', RatingUpgrade::class)->where('status', TaskStatus::COMPLETED->value)->count());
    }

    #[Test]
    public function change_mentor_replaces_the_mentor_and_keeps_active_training(): void
    {
        $old = $this->userWithRole('mentor');
        $new = $this->userWithRole('mentor');
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        $this->passTheory($training);
        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]);
        $training->mentors()->attach($old->id, ['expire_at' => now()->addYear()]);

        $this->actingAs($this->userWithRole('atc-training-manager'))
            ->patch(route('training.update.details', $training->id), ['status' => TrainingStatus::ACTIVE_TRAINING->value, 'mentors' => [$new->id]])->assertRedirect();

        $this->assertSame([$new->id], $training->mentors()->pluck('users.id')->all());
        $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $training->fresh()->status);
        $this->assertNull(VatssaTrainingMeta::for($training)->fresh()->mentor_lost_at);
    }

    #[Test]
    public function the_training_type_rules_follow_division_rating_and_activity(): void
    {
        config(['app.mode' => 'division', 'app.owner_code' => 'SSA']);
        $rules = VatssaTrainingRules::class;
        $s2 = Rating::firstOrCreate(['name' => 'S2'], ['vatsim_rating' => 3, 'description' => 'S2']);
        $s3 = Rating::firstOrCreate(['name' => 'S3'], ['vatsim_rating' => 4, 'description' => 'S3']);

        $visitor = User::factory()->create(['division' => 'EUD', 'rating' => 4]); // S3 from another division
        $this->assertNotNull($rules::problem($visitor, $rules::STANDARD, collect([$s3])), 'A visitor gets no Standard training.');
        $this->assertNull($rules::problem($visitor, $rules::FAMILIARISATION, collect([$s3])));
        $this->assertNotNull($rules::problem($visitor, $rules::FAMILIARISATION, collect([$s2])), 'An S3 does an S3 Familiarisation only.');
        $this->assertNull($rules::problem($visitor, $rules::TRANSFER, collect([$s2])), 'Transfer: any division, any rating, if not on the roster.');
        $this->assertNotNull($rules::problem(User::factory()->create(['division' => 'EUD', 'rating' => 3]), $rules::FAMILIARISATION, collect([$s2])), 'Familiarisation needs S3 or higher.');

        $inactive = User::factory()->create(['division' => 'SSA', 'rating' => 3]);
        $this->assertNotNull($rules::problem($inactive, $rules::STANDARD, collect([$s3])), 'From S1 up, Standard needs an active controller.');
        $this->assertNull($rules::problem($inactive, $rules::REFRESH, collect([$s2])));
        $this->assertNotNull($rules::problem($inactive, $rules::FAMILIARISATION, collect([$s3])), 'A member gets no Familiarisation.');
        $this->assertNull($rules::problem($inactive, $rules::TRANSFER, collect([$s2])));
        $this->assertNull($rules::problem($inactive, $rules::FAST_TRACK, collect([$s3])), 'Fast-track: membership is the only requirement.');
    }

    #[Test]
    public function completing_needs_awaiting_exam_and_a_passed_exam_report(): void
    {
        $atm = $this->userWithRole('atc-training-manager');
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        $this->passTheory($training);
        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::AWAITING_EXAM->value]);

        $this->actingAs($atm)->patch(route('training.update.details', $training->id), ['status' => TrainingStatus::COMPLETED->value])->assertSessionHasErrors('status');
        $this->assertSame(TrainingStatus::AWAITING_EXAM, $training->fresh()->status);

        TrainingExamination::create(['training_id' => $training->id, 'examiner_id' => $atm->id, 'examination_date' => now()->format('Y-m-d'), 'position_id' => Position::factory()->create()->id, 'result' => 'PASSED']);
        DB::table('trainings')->where('id', $training->id)->update(['type' => VatssaTrainingRules::FAMILIARISATION]);
        $this->actingAs($atm)->patch(route('training.update.details', $training->id), ['status' => TrainingStatus::COMPLETED->value])->assertSessionHasNoErrors();
        $this->assertSame(TrainingStatus::COMPLETED, $training->fresh()->status);
        $this->assertTrue(VatssaRequest::where('training_id', $training->id)->where('type', 'visiting_endorsement')->exists(), 'A completed Familiarisation raises a Visiting endorsement request.');
    }

    #[Test]
    public function a_training_in_the_theory_stage_cannot_be_paused(): void
    {
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::IN_QUEUE);
        $this->actingAs($this->userWithRole('atc-training-manager'))
            ->post(route('vatssa.training.pause', $training->id), ['until' => now()->addWeek()->format('Y-m-d'), 'reason' => 'away'])->assertSessionHasErrors();
        $this->assertNull($training->fresh()->paused_at);
    }

    #[Test]
    public function a_coordinator_adds_tasks_and_open_requests_highlights_the_training(): void
    {
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        $this->passTheory($training);
        $pc = $this->userWithRole('pipeline-coordinator');

        $this->actingAs($pc)->post(route('vatssa.training.request', $training->id), ['type' => 'other', 'message' => 'check the queue place'])->assertRedirect();
        $this->actingAs($pc)->post(route('vatssa.training.request', $training->id), ['type' => 'other', 'message' => 'and the area'])->assertRedirect();
        $this->assertSame(2, VatssaRequest::where('training_id', $training->id)->where('status', 'open')->count(), 'Several tasks may be open at once.');

        $this->actingAs($pc)->post(route('vatssa.training.request', $training->id), ['type' => 'loa', 'message' => 'x', 'until' => now()->addWeek()->format('Y-m-d')])->assertRedirect();
        $this->actingAs($pc)->get(route('requests'))->assertOk()->assertSee('Action needed only');
    }

    #[Test]
    public function no_report_can_be_written_on_a_training_in_the_theory_stage(): void
    {
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::IN_QUEUE);
        $atm = $this->userWithRole('atc-training-manager');

        $this->assertFalse($atm->can('create', [TrainingReport::class, $training]));
        $this->assertFalse($atm->can('create', [TrainingExamination::class, $training]));
    }

    #[Test]
    public function mark_ready_for_exam_moves_the_training_and_closes_the_mentors_request(): void
    {
        $mentor = $this->userWithRole('mentor');
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        $this->passTheory($training);
        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]);
        $training->mentors()->attach($mentor->id, ['expire_at' => now()->addYear()]);
        $this->actingAs($mentor)->post(route('vatssa.training.request', $training->id), ['type' => 'exam_ready', 'message' => 'ready'])->assertRedirect();

        $actions = collect(VatssaTheoryStage::statusActions($training->fresh()))->pluck('label')->all();
        $this->assertSame(['Mark ready for exam', 'Close training'], $actions);

        $this->actingAs($this->userWithRole('pipeline-coordinator'))
            ->patch(route('training.update.details', $training->id), ['status' => TrainingStatus::AWAITING_EXAM->value, 'mentors' => [$mentor->id]])->assertSessionHasNoErrors();

        $this->assertSame(TrainingStatus::AWAITING_EXAM, $training->fresh()->status);
        $this->assertSame(VatssaRequest::DONE, VatssaRequest::where('type', 'exam_ready')->first()->status);
        $this->assertSame(['Mark not ready for exam', 'Close training'], collect(VatssaTheoryStage::statusActions($training->fresh()))->pluck('label')->all());
    }

    #[Test]
    public function the_rating_each_type_may_train_follows_the_current_rating(): void
    {
        $r = VatssaTrainingRules::class;
        $v = fn (string ...$names) => array_map(fn ($n) => constant(VatsimRating::class . '::' . $n), $names);
        $all = $v('S1', 'S2', 'S3', 'C1');
        $cases = [
            // current => [Standard, Refresh, Familiarisation]
            'OBS' => [$v('S1'), [], []],
            'S1' => [$v('S2'), $v('S1'), []],
            'S2' => [$v('S3'), $v('S2'), []],
            'S3' => [$v('C1'), $v('S3'), $v('S3')],
            'C1' => [[], $v('C1'), $v('C1')],
            'C3' => [[], $v('C1'), $v('C1')],
            'I1' => [$all, $all, $v('S3', 'C1')],
            'I3' => [$all, $all, $v('S3', 'C1')],
            'SUP' => [$all, $all, $v('S3', 'C1')],
            'ADM' => [$all, $all, $v('S3', 'C1')],
        ];
        foreach ($cases as $current => [$standard, $refresh, $familiarisation]) {
            $c = constant(VatsimRating::class . '::' . $current);
            $this->assertSame($standard, $r::allowedRatings($r::STANDARD, $c), "Standard for $current");
            $this->assertSame($refresh, $r::allowedRatings($r::REFRESH, $c), "Refresh for $current");
            $this->assertSame($familiarisation, $r::allowedRatings($r::FAMILIARISATION, $c), "Familiarisation for $current");
            $this->assertSame($all, $r::allowedRatings($r::FAST_TRACK, $c), "Fast-track for $current");
            $this->assertSame($all, $r::allowedRatings($r::TRANSFER, $c), "Transfer for $current");
        }

        config(['app.mode' => 'division', 'app.owner_code' => 'SSA']);
        foreach (['S1' => 2, 'S2' => 3, 'S3' => 4, 'C1' => 5] as $name => $id) {
            Rating::firstOrCreate(['name' => $name], ['vatsim_rating' => $id, 'description' => $name]);
        }
        $options = VatssaTrainingRules::options(User::factory()->create(['division' => 'SSA', 'rating' => 12]));
        $this->assertFalse($options[$r::STANDARD]['ok'], 'Standard from S1 up needs an active place on the roster.');
        $this->assertSame('S1 or S2 or S3 or C1', $options[$r::STANDARD]['rating']);
        $this->assertTrue($options[$r::FAST_TRACK]['ok']);
        $this->assertSame('S1 or S2 or S3 or C1', $options[$r::REFRESH]['rating']);
        $this->assertSame('S3 or C1', $options[$r::FAMILIARISATION]['rating']);
        $this->assertFalse($options[$r::FAMILIARISATION]['ok'], 'An ADM in VATSSA is a member: no Familiarisation.');
    }

    #[Test]
    public function suspended_and_inactive_accounts_get_no_training_at_all(): void
    {
        config(['app.mode' => 'division', 'app.owner_code' => 'SSA']);
        $s1 = Rating::firstOrCreate(['name' => 'S1'], ['vatsim_rating' => 2, 'description' => 'S1']);
        foreach ([0 => 'suspended', -1 => 'inactive'] as $rating => $word) {
            $user = User::factory()->create(['division' => 'SSA', 'rating' => $rating]);
            foreach (array_keys(VatssaTrainingRules::TYPE_NAMES) as $type) {
                $this->assertStringContainsString($word, (string) VatssaTrainingRules::problem($user, $type, collect([$s1])));
                $this->assertFalse(VatssaTrainingRules::options($user)[$type]['ok']);
            }
        }
    }

    /** An Active training with a mentor, for the tests below. */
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
    public function closing_a_training_releases_its_mentor(): void
    {
        [$training, $mentor] = $this->activeWithMentor();
        $this->actingAs($this->userWithRole('atc-training-manager'))
            ->patch(route('training.update.details', $training->id), ['status' => TrainingStatus::CLOSED_BY_STAFF->value, 'closed_reason' => 'gone', 'mentors' => [$mentor->id]]);
        $this->assertSame(TrainingStatus::CLOSED_BY_STAFF, $training->fresh()->status);
        $this->assertSame(0, $training->mentors()->count());
    }

    #[Test]
    public function open_requests_lists_requests_on_trainings_it_does_not_show(): void
    {
        $theory = $this->trainingFor(User::factory()->create(), TrainingStatus::IN_QUEUE);
        VatssaRequest::raise($theory, 'other', 'Check this student', null);
        VatssaRequest::raise($theory, 'other', 'And this', null);

        // Open requests counts them on its Special requests button; that page lists them (3 Dec).
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin)->get('/trainings')->assertOk()->assertSee('Special tasks')->assertSee('id="vtSpecialCount">2<', false);
        $this->actingAs($admin)->get(route('vatssa.requests.index'))->assertOk()
            ->assertSeeInOrder([$theory->user->name, 'Theory stage'])->assertSee('Check this student')->assertSee('And this');
    }

    #[Test]
    public function the_mentor_watch_repairs_a_mentor_in_the_wrong_stage(): void
    {
        $this->passTheory($this->training);
        $waiting = $this->training;
        $theory = $this->trainingFor(User::factory()->create(), TrainingStatus::IN_QUEUE);
        $mentor = $this->userWithRole('mentor');
        $waiting->mentors()->attach($mentor->id, ['expire_at' => now()->addYear()]);
        $theory->mentors()->attach($mentor->id, ['expire_at' => now()->addYear()]);

        $this->artisan('vatssa:mentor-watch')->assertSuccessful();

        $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $waiting->fresh()->status);
        $this->assertSame(1, $waiting->mentors()->count());
        $this->assertSame(TrainingStatus::IN_QUEUE, $theory->fresh()->status);
        $this->assertSame(0, $theory->mentors()->count());
    }

    #[Test]
    public function pausing_settles_an_open_activity_check(): void
    {
        [$training] = $this->activeWithMentor();
        $this->actingAs($this->userWithRole('pipeline-coordinator'))->post(route('vatssa.training.interest', $training->id))->assertSessionHasNoErrors();
        app(VatssaPause::class)->pause($training, now()->addMonth(), 'Exams at school', null);

        TrainingInterest::where('training_id', $training->id)->update(['deadline' => now()->subMinute()]);
        $this->artisan('vatssa:interest-watch')->assertSuccessful();

        $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $training->fresh()->status);
    }

    #[Test]
    public function my_training_shows_an_activity_check_during_active_training(): void
    {
        [$training] = $this->activeWithMentor();
        $this->actingAs($this->userWithRole('pipeline-coordinator'))->post(route('vatssa.training.interest', $training->id))->assertSessionHasNoErrors();

        $this->actingAs($training->user)->followingRedirects()->get(route('vatssa.my-training'))->assertOk()->assertSee('Yes, I am still interested');
    }

    #[Test]
    public function my_training_is_gone_while_the_stage_is_off(): void
    {
        config(['vatssa.theory_stage' => false]);
        $this->actingAs($this->training->user)->get(route('vatssa.my-training'))->assertNotFound();
    }

    #[Test]
    public function the_moodle_card_is_for_staff_not_the_member(): void
    {
        $member = $this->training->user;
        $this->actingAs($member)->get(route('user.show', $member->id))->assertOk()->assertDontSee('Enrolled courses');
        $this->actingAs($this->userWithRole('admin'))->get(route('user.show', $member->id))->assertOk()->assertSee('Enrolled courses');
    }

    #[Test]
    public function an_unanswered_interest_check_closes_a_training_in_progress(): void
    {
        [$training] = $this->activeWithMentor();
        $this->actingAs($this->userWithRole('pipeline-coordinator'))->post(route('vatssa.training.interest', $training->id))->assertSessionHasNoErrors();
        $interest = TrainingInterest::where('training_id', $training->id)->firstOrFail();

        $interest->forceFill(['deadline' => now()->subMinute()])->save();
        $this->artisan('vatssa:interest-watch')->assertSuccessful();

        $this->assertSame(TrainingStatus::CLOSED_BY_SYSTEM, $training->fresh()->status);
        $this->assertSame(0, $training->mentors()->count());
    }

    #[Test]
    public function a_student_on_leave_joins_the_priority_list_on_the_day_it_ends(): void
    {
        [$training] = $this->activeWithMentor();
        $this->actingAs($this->userWithRole('atc-training-manager'))
            ->post(route('vatssa.training.pause', $training->id), ['until' => now()->addWeeks(2)->format('Y-m-d'), 'reason' => 'exams', 'mentor' => 'remove'])->assertSessionHasNoErrors();

        $this->assertSame(0, $training->mentors()->count());
        $this->assertNotNull($training->fresh()->paused_at);
        $until = VatssaTrainingMeta::find($training->id)->paused_until->toDateString();

        // The five-minute watch leaves it off the list for the whole leave.
        $this->artisan('vatssa:mentor-watch')->assertSuccessful();
        $this->assertFalse(VatssaPipelines::isPriority($training->fresh()));
        $this->assertNull(VatssaTrainingMeta::find($training->id)->mentor_lost_at);

        // The scheduler ran a day late: the date is still the day the leave ended.
        $this->travelTo(Carbon::parse($until)->addDay()->setTime(0, 5));
        $this->artisan('vatssa:pause-resume')->assertSuccessful();
        $this->artisan('vatssa:mentor-watch')->assertSuccessful();
        $this->assertTrue(VatssaPipelines::isPriority($training->fresh()));
        $this->assertSame($until, VatssaTrainingMeta::find($training->id)->mentor_lost_at->toDateString());
    }

    #[Test]
    public function ending_leave_early_uses_that_day_and_resuming_twice_changes_nothing(): void
    {
        config(['vatssa.theory_automation' => true]);
        [$training] = $this->activeWithMentor();
        $this->actingAs($this->userWithRole('atc-training-manager'));
        $this->post(route('vatssa.training.pause', $training->id), ['until' => now()->addMonth()->format('Y-m-d'), 'reason' => 'exams', 'mentor' => 'remove']);

        $this->travel(3)->days();
        $early = now()->toDateString();
        $this->post(route('vatssa.training.resume', $training->id))->assertRedirect();
        $this->travel(2)->days();
        $this->post(route('vatssa.training.resume', $training->id))->assertRedirect();

        $this->assertSame($early, VatssaTrainingMeta::find($training->id)->mentor_lost_at->toDateString());
        $this->assertCount(1, Notification::sent($training->user, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'resumed'));
        Notification::assertSentTo($training->user, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'mentor_changed_paused');
        Notification::assertNotSentTo($training->user, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'mentor_changed');
    }

    #[Test]
    public function leave_takes_a_student_off_the_priority_list_and_restarts_their_date(): void
    {
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::ACTIVE_TRAINING);
        $this->passTheory($training);
        VatssaTrainingMeta::for($training)->forceFill(['mentor_lost_at' => now()->subDays(5), 'priority_reason' => 'Lost their mentor'])->save();
        app(VatssaPause::class)->pause($training, now()->addWeek()->startOfDay(), 'exams', null);
        $this->assertNull(VatssaTrainingMeta::find($training->id)->mentor_lost_at);

        // A row from before this rule (paused, with a date) is never on the list, and the watch clears it.
        VatssaTrainingMeta::find($training->id)->forceFill(['mentor_lost_at' => now()->subDays(5)])->save();
        $this->assertFalse(VatssaPipelines::isPriority($training->fresh()));
        $this->artisan('vatssa:mentor-watch')->assertSuccessful();
        $this->assertNull(VatssaTrainingMeta::find($training->id)->mentor_lost_at);

        $this->travel(8)->days();
        $this->artisan('vatssa:pause-resume')->assertSuccessful();
        $this->assertTrue(VatssaPipelines::isPriority($training->fresh()));
        $this->assertTrue(VatssaTrainingMeta::find($training->id)->mentor_lost_at->gt(now()->subDays(2)), 'The old place is not kept.');
    }

    #[Test]
    public function losing_the_mentor_during_leave_or_getting_one_back_follows_the_same_rule(): void
    {
        config(['vatssa.theory_automation' => true]);
        [$training, $mentor] = $this->activeWithMentor();
        $pause = app(VatssaPause::class);
        $pause->pause($training, now()->addWeek(), 'exams', null); // mentor kept
        $this->actingAs($this->userWithRole('atc-training-manager'))
            ->post(route('vatssa.training.mentor-lost', $training->id), ['mentors' => [$mentor->id], 'reason' => 'left'])->assertSessionHasNoErrors();
        $this->assertFalse(VatssaPipelines::isPriority($training->fresh()));
        Notification::assertSentTo($training->user, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'mentor_changed_paused');

        // A new mentor lined up before the leave ends: straight back to training, no priority list.
        $training->mentors()->attach($this->userWithRole('mentor')->id, ['expire_at' => now()->addYear()]);
        $pause->resume($training->fresh(), null);
        $this->assertFalse(VatssaPipelines::isPriority($training->fresh()));
        $this->assertNull(VatssaTrainingMeta::find($training->id)->mentor_lost_at);
    }

    #[Test]
    public function the_atc_training_manager_can_move_a_waiting_training_to_the_priority_list(): void
    {
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        $this->passTheory($training);

        $this->actingAs($this->userWithRole('pipeline-coordinator'))
            ->post(route('vatssa.training.priority', $training->id), ['action' => 'add', 'reason' => 'x'])->assertForbidden();
        $this->actingAs($this->userWithRole('atc-training-manager'))
            ->post(route('vatssa.training.priority', $training->id), ['action' => 'add', 'reason' => 'lost a mentor before'])->assertRedirect();

        $this->assertTrue(VatssaPipelines::isPriority($training->fresh()));
        $this->assertNull(VatssaPipelines::position($training->fresh()), 'Off the normal waiting list while on priority.');
    }

    #[Test]
    public function changing_the_mentor_while_awaiting_exam_goes_back_to_active_training(): void
    {
        [$training, $old] = $this->activeWithMentor();
        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::AWAITING_EXAM->value]);
        $new = $this->userWithRole('mentor');

        $this->actingAs($this->userWithRole('atc-training-manager'))
            ->patch(route('training.update.details', $training->id), ['status' => TrainingStatus::AWAITING_EXAM->value, 'mentors' => [$new->id]])->assertSessionHasNoErrors();

        $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $training->fresh()->status);
        $this->assertSame([$new->id], $training->mentors()->pluck('users.id')->all());
    }

    #[Test]
    public function mentor_lost_while_awaiting_exam_goes_back_to_active_on_the_priority_list(): void
    {
        [$training, $mentor] = $this->activeWithMentor();
        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::AWAITING_EXAM->value]);

        $this->actingAs($this->userWithRole('atc-training-manager'))
            ->post(route('vatssa.training.mentor-lost', $training->fresh()->id), ['mentors' => [$mentor->id], 'reason' => 'left'])->assertRedirect();

        $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $training->fresh()->status);
        $this->assertTrue(VatssaPipelines::isPriority($training->fresh()));
    }

    #[Test]
    public function staff_creating_a_training_below_the_hour_requirement_need_the_hour_override(): void
    {
        $rules = VatssaTrainingRules::class;
        $s3 = Rating::firstOrCreate(['name' => 'S3'], ['vatsim_rating' => 4, 'description' => 'S3']);
        $this->area->ratings()->syncWithoutDetaching([$s3->id => ['hour_requirement' => 50]]);
        $short = User::factory()->create(['rating' => 3]);
        $enough = User::factory()->create(['rating' => 3]);
        Http::fake([
            'api.vatsim.net/v2/members/' . $short->id . '/stats' => Http::response(['s2' => 20]),
            'api.vatsim.net/v2/members/' . $enough->id . '/stats' => Http::response(['s2' => 60]),
        ]);

        $this->assertStringContainsString('20 hours on S2', $rules::hoursProblem($short, collect([$s3]), $this->area->id));
        $this->assertNull($rules::hoursProblem($enough, collect([$s3]), $this->area->id));
    }

    #[Test]
    public function endorsements_need_the_area_minimum_rating_and_an_active_roster_place(): void
    {
        $rules = VatssaTrainingRules::class;
        $endorsement = Rating::factory()->create(['name' => 'TWR+', 'vatsim_rating' => null]);
        $this->area->ratings()->syncWithoutDetaching([$endorsement->id => ['required_vatsim_rating' => 4]]);

        $s2 = User::factory()->create(['rating' => 3]);
        $this->assertStringContainsString('needs a S3 rating', $rules::problem($s2, $rules::STANDARD, collect([$endorsement]), $this->area->id));
        $s3 = User::factory()->create(['rating' => 4]);
        $this->assertStringContainsString('active place on the roster', $rules::problem($s3, $rules::STANDARD, collect([$endorsement]), $this->area->id), 'Endorsement-only training needs an active controller.');
    }

    #[Test]
    public function familiarisation_is_refused_when_a_visiting_endorsement_already_covers_the_rating(): void
    {
        config(['app.mode' => 'division', 'app.owner_code' => 'SSA']);
        $rules = VatssaTrainingRules::class;
        $s2 = Rating::firstOrCreate(['name' => 'S3'], ['vatsim_rating' => 4, 'description' => 'S3']); // Familiarisation is S3 or C1
        $visitor = User::factory()->create(['division' => 'EUD', 'rating' => 4]);
        $this->assertNull($rules::problem($visitor, $rules::FAMILIARISATION, collect([$s2])));

        $endorsement = (new Endorsement)->forceFill(['user_id' => $visitor->id, 'type' => 'VISITING', 'valid_from' => now(), 'issued_by' => $visitor->id, 'revoked' => false, 'expired' => false]);
        $endorsement->save();
        $endorsement->ratings()->attach($s2->id);
        $this->assertNotNull($rules::problem($visitor->fresh(), $rules::FAMILIARISATION, collect([$s2])));
    }

    #[Test]
    public function the_theory_stage_button_is_only_for_those_who_can_open_the_page(): void
    {
        $url = route('vatssa.theory.list');
        foreach (['pipeline-coordinator' => true, 'atc-training-manager' => true, 'admin' => true] as $role => $allowed) {
            $user = $this->userWithRole($role);
            $page = $this->actingAs($user)->get('/trainings')->assertOk();
            $allowed ? $page->assertSee($url, false) : $page->assertDontSee($url, false);
            $this->actingAs($user)->get($url)->assertStatus($allowed ? 200 : 403);
        }
    }

    #[Test]
    public function the_create_form_shows_overrides_only_to_those_who_can_use_them(): void
    {
        $this->actingAs($this->userWithRole('atc-training-manager'))->get(route('training.create'))->assertOk()
            ->assertSee('name="discordOverride"', false)->assertSee('name="discordOverrideReason"', false)
            ->assertSee('name="hoursOverride"', false)->assertSee('name="hoursOverrideReason"', false)
            ->assertDontSee('name="moodleOverride"', false); // the Moodle waiver was removed (3 Dec)
        $this->actingAs($this->userWithRole('pipeline-coordinator'))->get(route('training.create'))->assertOk()
            ->assertDontSee('name="discordOverride"', false)->assertDontSee('name="hoursOverride"', false)->assertDontSee('name="moodleOverride"', false);
    }

    #[Test]
    public function sending_mentor_lost_twice_gives_a_message_and_records_it_once(): void
    {
        config(['vatssa.theory_automation' => true]);
        [$training, $mentor] = $this->activeWithMentor();
        $lines = fn () => $training->activities()->where('type', 'MENTOR')->whereNull('new_data')->count();
        $before = $lines();
        $this->actingAs($this->userWithRole('atc-training-manager'));
        $send = fn () => $this->post(route('vatssa.training.mentor-lost', $training->id), ['mentors' => [$mentor->id], 'reason' => 'left']);

        $send()->assertRedirect()->assertSessionHasNoErrors();
        $send()->assertRedirect()->assertSessionHasErrors();

        $this->assertSame($before + 1, $lines());
        $this->assertCount(1, Notification::sent($mentor, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'mentor_released'));
    }

    #[Test]
    public function removing_a_mentor_who_is_already_gone_records_and_emails_nothing(): void
    {
        config(['vatssa.theory_automation' => true]);
        [$training, $mentor] = $this->activeWithMentor();
        $stale = $training->mentors()->get(); // a second request that loaded the page's mentor before the first removed them
        $training->mentors()->detach();
        $before = $training->activities()->count();

        app(VatssaTheory::class)->removeMentors($training, $stale, null, 'Mentor left the training team');

        $this->assertSame($before, $training->activities()->count());
        Notification::assertNotSentTo($mentor, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'mentor_released');
    }

    #[Test]
    public function actions_from_an_old_page_give_a_message_not_an_error_page(): void
    {
        $this->actingAs($this->userWithRole('atc-training-manager'));
        $active = $this->trainingFor(User::factory()->create(), TrainingStatus::ACTIVE_TRAINING); // no mentor any more
        $closed = $this->trainingFor(User::factory()->create(), TrainingStatus::CLOSED_BY_STAFF);

        $this->post(route('vatssa.training.interest', $active->id))->assertRedirect()->assertSessionHasErrors();
        $this->post(route('vatssa.training.priority', $active->id), ['action' => 'add', 'reason' => 'Old page'])->assertRedirect()->assertSessionHasErrors();
        $this->post(route('vatssa.training.pause', $closed->id), ['until' => now()->addMonth()->format('Y-m-d'), 'reason' => 'Old page'])
            ->assertRedirect()->assertSessionHasErrors();
    }

    /** What staff post to create an S1 training for a new VATSSA member. */
    private function newS1Training(): array
    {
        config(['app.mode' => 'division', 'app.owner_code' => 'SSA']);
        $s1 = Rating::factory()->create(['vatsim_rating' => 2, 'name' => 'S1']);

        return ['user_id' => User::factory()->create(['division' => 'SSA', 'rating' => 1])->id, 'training_area' => $this->area->id, 'ratings' => [$s1->id], 'type' => 1];
    }

    #[Test]
    public function the_moodle_waiver_is_gone(): void
    {
        // Removed on 3 Dec: staff use Pass by override or Not required instead.
        $atm = $this->userWithRole('atc-training-manager');
        $this->actingAs($atm)->post(route('vatssa.training.requirement', $this->training->id), ['what' => 'moodle', 'reason' => 'Cannot use it'])
            ->assertSessionHasErrors('what');
        $this->assertNull(VatssaTrainingMeta::find($this->training->id)?->moodle_override_by);
        $this->actingAs($atm)->get(route('training.show', $this->training->id))->assertOk()->assertDontSee('Waive Moodle');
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
    public function reopening_into_the_theory_stage_drops_the_old_mentor(): void
    {
        [$training, $mentor] = $this->closedWithOldMentor();
        $this->actingAs($this->userWithRole('atc-training-manager'))
            ->patch(route('training.update.details', $training->id), ['status' => TrainingStatus::IN_QUEUE->value, 'mentors' => [$mentor->id]])
            ->assertSessionHasNoErrors();

        $this->assertSame(TrainingStatus::IN_QUEUE, $training->fresh()->status);
        $this->assertSame(0, $training->mentors()->count());
        $this->assertSame(1, $training->activities()->where('type', 'MENTOR')->count(), 'The removal is on the timeline once.');
    }

    #[Test]
    public function reopening_onto_the_waiting_list_does_not_start_training_with_the_old_mentor(): void
    {
        [$training, $mentor] = $this->closedWithOldMentor();
        $this->passTheory($training);
        $this->actingAs($this->userWithRole('atc-training-manager'))
            ->patch(route('training.update.details', $training->id), ['status' => TrainingStatus::PRE_TRAINING->value, 'mentors' => [$mentor->id]])
            ->assertSessionHasNoErrors();

        $this->assertSame(TrainingStatus::PRE_TRAINING, $training->fresh()->status);
        $this->assertSame(0, $training->mentors()->count());
    }

    #[Test]
    public function the_reopen_dialog_does_not_send_the_old_mentor(): void
    {
        [$training, $mentor] = $this->closedWithOldMentor();
        $this->actingAs($this->userWithRole('atc-training-manager'))->get(route('training.show', $training->id))->assertOk()
            ->assertSee('vtStatusReopen', false)
            ->assertDontSee('name="mentors[]" value="' . $mentor->id . '"', false);
    }

    #[Test]
    public function a_closed_training_cannot_be_reopened_while_another_is_open(): void
    {
        $closed = $this->trainingFor(User::factory()->create(), TrainingStatus::CLOSED_BY_STAFF);
        $this->assertNotEmpty(VatssaTheoryStage::allowedTargets($closed));
        $this->trainingFor($closed->user, TrainingStatus::IN_QUEUE);
        $this->assertSame([], VatssaTheoryStage::allowedTargets($closed->fresh()));
    }

    #[Test]
    public function a_rating_change_at_vatsim_during_training_tells_staff(): void
    {
        [$training] = $this->activeWithMentor(); // trains S2 (the test rating)
        $training->user->forceFill(['rating' => 2])->saveQuietly(); // the factory rating is random: start from S1
        $training->user->update(['rating' => 3]);

        $this->assertSame(1, VatssaRequest::open()->where('training_id', $training->id)->where('type', 'other')->count());
        $this->assertSame(1, VatssaStaffAlert::where('kind', 'rating_changed')->count());
        $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $training->fresh()->status, 'The training itself is left alone.');
    }

    #[Test]
    public function a_training_moved_to_priority_is_listed_once(): void
    {
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::PRE_TRAINING);
        $this->passTheory($training);
        app(VatssaTheory::class)->setPriority($training, 'moved', null);

        $ordered = VatssaTheoryListController::orderOpen(collect([$training->fresh()]));
        $this->assertCount(1, $ordered);
    }

    #[Test]
    public function a_training_awaiting_its_exam_is_not_paused_and_keeps_its_mentor(): void
    {
        [$training, $mentor] = $this->activeWithMentor();
        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::AWAITING_EXAM->value]);

        // Refused (2 Dec): staff cancel the CPT and mark it not ready first.
        $this->actingAs($this->userWithRole('atc-training-manager'))
            ->post(route('vatssa.training.pause', $training->id), ['until' => now()->addWeeks(2)->format('Y-m-d'), 'reason' => 'away', 'mentor' => 'remove'])->assertSessionHasErrors();

        $this->assertSame(TrainingStatus::AWAITING_EXAM, $training->fresh()->status);
        $this->assertTrue($training->mentors()->get()->contains($mentor));
        $this->assertNull($training->fresh()->paused_at);
    }

    #[Test]
    public function the_expected_upgrade_after_a_passed_exam_raises_no_rating_alert(): void
    {
        [$training, $mentor] = $this->activeWithMentor();
        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::AWAITING_EXAM->value]);
        TrainingExamination::create(['training_id' => $training->id, 'examiner_id' => $mentor->id, 'examination_date' => now()->format('Y-m-d'), 'position_id' => Position::factory()->create()->id, 'result' => 'PASSED']);
        VatssaRequest::query()->delete();

        $training->user->update(['rating' => 3]);
        $this->assertSame(0, VatssaStaffAlert::where('kind', 'rating_changed')->count());
    }

    #[Test]
    public function a_training_without_a_mentor_cannot_be_marked_ready_for_exam(): void
    {
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::ACTIVE_TRAINING);
        $this->assertNotContains(TrainingStatus::AWAITING_EXAM, VatssaTheoryStage::allowedTargets($training));

        $training->mentors()->attach($this->userWithRole('mentor')->id, ['expire_at' => now()->addYear()]);
        $this->assertContains(TrainingStatus::AWAITING_EXAM, VatssaTheoryStage::allowedTargets($training->fresh()));
    }

    #[Test]
    public function a_coordinator_cannot_edit_a_training_in_the_theory_stage(): void
    {
        $training = $this->trainingFor(User::factory()->create(), TrainingStatus::IN_QUEUE);
        $this->assertFalse($this->userWithRole('pipeline-coordinator')->can('edit', [Training::class, $training]));
        $this->assertTrue($this->userWithRole('atc-training-manager')->can('edit', [Training::class, $training]));
    }

    #[Test]
    public function open_requests_show_the_sections_and_hide_the_theory_stage(): void
    {
        $waiting = $this->trainingFor(User::factory()->create(['first_name' => 'Waiting', 'last_name' => 'Student']), TrainingStatus::PRE_TRAINING);
        $this->passTheory($waiting);

        $this->actingAs($this->userWithRole('atc-training-manager'))->get(route('requests'))->assertOk()
            ->assertSee('Waiting for a mentor')
            ->assertSee('Waiting Student')
            ->assertDontSee($this->training->user->name);

        config(['vatssa.theory_stage' => false]);
        $this->actingAs($this->userWithRole('atc-training-manager'))->get(route('requests'))->assertOk()
            ->assertSee('Open training requests');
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
