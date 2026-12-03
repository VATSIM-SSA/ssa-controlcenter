<?php

namespace Tests\Feature;

use App\Helpers\InterestStatus;
use App\Helpers\TrainingStatus;
use App\Http\Controllers\TrainingActivityController;
use App\Http\Controllers\VatssaDiscordSyncController;
use App\Jobs\VatssaTheoryJob;
use App\Models\Area;
use App\Models\Endorsement;
use App\Models\Rating;
use App\Models\Training;
use App\Models\TrainingExamination;
use App\Models\TrainingInterest;
use App\Models\User;
use App\Models\VatssaEmailLog;
use App\Models\VatssaRequest;
use App\Models\VatssaStaffAlert;
use App\Models\VatssaTheoryExam;
use App\Models\VatssaTheoryResult;
use App\Models\VatssaTrainingMeta;
use App\Notifications\TrainingClosedNotification;
use App\Notifications\TrainingInterestNotification;
use App\Notifications\VatssaTemplatedNotification;
use App\Services\VatssaDiscordState;
use App\Services\VatssaEnrolment;
use App\Services\VatssaPause;
use App\Services\VatssaPipelines;
use App\Services\VatssaTheory;
use App\Services\VatssaTheoryFlow;
use App\Services\VatssaTheoryStage;
use App\Services\VatssaTrainingRules;
use App\Services\VatssaVatsimFacts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * VATSSA: one test per problem found in the full review of the theory stage (30 Nov 2026).
 */
class VatssaTheoryReviewTest extends TestCase
{
    use RefreshDatabase;

    private Area $area;

    private Rating $s2;

    private Rating $s3;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['vatssa.theory_stage' => true, 'vatssa.theory_automation' => false, 'vatssa.moodle.url' => 'http://moodle.test', 'vatssa.moodle.token' => 'token']);
        $this->area = Area::factory()->create();
        $this->s2 = Rating::factory()->create(['vatsim_rating' => 3, 'name' => 'S2']);
        $this->s3 = Rating::factory()->create(['vatsim_rating' => 4, 'name' => 'S3']);
        VatssaTheoryExam::create(['rating_id' => $this->s2->id, 'moodle_course_id' => 10, 'moodle_quiz_id' => 100]);
    }

    private function training(TrainingStatus $status, ?Rating $rating = null, array $extra = []): Training
    {
        $training = Training::factory()->create(['user_id' => User::factory()->create()->id, 'area_id' => $this->area->id, 'status' => $status->value, 'type' => 1] + $extra);
        $training->ratings()->attach(($rating ?? $this->s2)->id);

        return $training->fresh();
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create();
        $user->roleAssignments()->create(['role' => $role, 'area_id' => $role === 'mentor' ? $this->area->id : null]);

        return $user;
    }

    private function waiting(int $daysAgo = 30): Training
    {
        $training = $this->training(TrainingStatus::PRE_TRAINING);
        VatssaTrainingMeta::for($training)->forceFill(['theory_state' => VatssaTrainingMeta::PASSED, 'queue_date' => now()->subDays($daysAgo)])->save();

        return $training->fresh();
    }

    /** @return array{0: Training, 1: User} */
    private function active(): array
    {
        $training = $this->waiting();
        $mentor = $this->staff('mentor');
        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]);
        $training->mentors()->attach($mentor->id, ['expire_at' => now()->addYear()]);

        return [$training->fresh(), $mentor];
    }

    private function moodleAttempt(int $id, bool $passed): array
    {
        return ['attempt_id' => $id, 'attempt_number' => 1, 'score_percent' => $passed ? 90 : 40, 'passed' => $passed, 'finished_at' => now()->toIso8601String()];
    }

    /**
     * @param  \Closure(): array<int, array<string, mixed>>  $attempts
     * @param  array<int, string>  $calls
     */
    private function fakeMoodle(\Closure $attempts, array &$calls = [], string $username = 'someone'): void
    {
        Http::fake(['moodle.test/*' => function (HttpRequest $request) use ($attempts, &$calls, $username) {
            $calls[] = $request['wsfunction'];

            return match ($request['wsfunction']) {
                'core_user_get_users_by_field' => Http::response([['id' => 5, 'username' => $username]]),
                'local_vatssa_get_exam_attempts' => Http::response(['attempts' => $attempts(), 'attempts_allowed' => 3, 'attempts_used' => 0]),
                default => Http::response(null),
            };
        }]);
    }

    // Both switches off ---------------------------------------------------------------------

    #[Test]
    public function with_the_stage_off_moodle_changes_no_status_and_makes_no_row(): void
    {
        config(['vatssa.theory_stage' => false]);
        $training = $this->training(TrainingStatus::IN_QUEUE);
        $flow = app(VatssaTheoryFlow::class);
        $flow->moodleLogin($training->user_id);
        $flow->recordAttempt($training->user_id, 100, $this->moodleAttempt(1, true));

        $this->assertSame(TrainingStatus::IN_QUEUE, $training->fresh()->status);
        $this->assertNull(VatssaTrainingMeta::find($training->id));
        $this->assertSame(1, VatssaTheoryResult::count(), 'The result itself is kept.');

        $this->actingAs($this->staff('admin'))->post(route('vatssa.training.theory', $training->id), ['state' => 'not_required', 'reason' => 'Old page'])->assertSessionHasErrors();
        app(VatssaTheory::class)->setManual($training, VatssaTrainingMeta::NOT_REQUIRED, 'training', 'x', $this->staff('admin'));
        $this->assertSame(TrainingStatus::IN_QUEUE, $training->fresh()->status);
    }

    #[Test]
    public function with_the_stage_off_coordinators_still_mark_theory_by_hand(): void
    {
        $training = $this->training(TrainingStatus::PRE_TRAINING);
        $coordinator = $this->staff('pipeline-coordinator');
        $this->actingAs($coordinator)->post(route('training.action.theory', $training->id), ['completed' => 1])->assertForbidden();

        config(['vatssa.theory_stage' => false]);
        $this->get(route('training.show', $training->id))->assertOk()->assertSee('Mark theory as completed');
        $this->post(route('training.action.theory', $training->id), ['completed' => 1])->assertRedirect($training->path());
        $this->post(route('training.action.theory', $training->id), ['completed' => 1]);
        $this->assertTrue((bool) $training->fresh()->theory_completed);
        $this->assertSame(1, $training->activities()->where('type', 'THEORY')->count(), 'A repeat changes nothing.');
        $this->get(route('requests'))->assertOk()->assertSee('Theory completed');
        $this->actingAs($training->user)->post(route('training.action.theory', $training->id), ['completed' => 0])->assertForbidden();
    }

    #[Test]
    public function with_the_stage_off_creating_needs_the_tick_box_and_not_discord(): void
    {
        config(['vatssa.theory_stage' => false]);
        VatssaDiscordState::put('presence_at', now()->toIso8601String()); // the bot reports; the student is not on Discord
        Http::fake(['api.vatsim.net/*' => Http::response([], 404)]);
        $student = User::factory()->create();
        $data = ['user_id' => $student->id, 'training_area' => $this->area->id, 'ratings' => [$this->s2->id], 'type' => 1, 'experience' => 1];
        $this->actingAs($this->staff('pipeline-coordinator'));

        $this->get(route('training.create'))->assertOk()->assertSee('id="requirementsAcknowledged"', false);
        $this->post(route('training.store'), $data)->assertSessionHasErrors();
        $this->assertFalse(Training::where('user_id', $student->id)->exists());
        $this->post(route('training.store'), $data + ['requirementsAcknowledged' => 1])->assertSessionHasNoErrors();
        $this->assertTrue(Training::where('user_id', $student->id)->exists());
    }

    #[Test]
    public function with_the_stage_on_creating_checks_discord_and_only_an_override_gets_past_it(): void
    {
        VatssaDiscordState::put('presence_at', now()->toIso8601String());
        Http::fake(['api.vatsim.net/*' => Http::response([], 404)]);
        config(['app.mode' => 'division', 'app.owner_code' => 'SSA']);
        $s1 = Rating::factory()->create(['vatsim_rating' => 2, 'name' => 'S1']);
        $student = User::factory()->create(['rating' => 1, 'division' => 'SSA']);
        $data = ['user_id' => $student->id, 'training_area' => $this->area->id, 'ratings' => [$s1->id], 'type' => 1, 'experience' => 1];
        $message = 'This member is not on the VATSSA Discord. Only the Discord override (with a reason) lets you create the training.';

        $this->actingAs($this->staff('pipeline-coordinator'));
        $this->post(route('training.store'), $data + ['requirementsAcknowledged' => 1, 'discordOverride' => 1, 'discordOverrideReason' => 'Not allowed to'])
            ->assertSessionHasErrors();
        $this->assertSame($message, session('errors')->first());
        $this->assertFalse(Training::where('user_id', $student->id)->exists());

        $this->actingAs($this->staff('admin'));
        $this->post(route('training.store'), $data + ['discordOverride' => 1, 'discordOverrideReason' => 'Joins this week'])->assertSessionHasNoErrors();
        $this->assertTrue(Training::where('user_id', $student->id)->exists());
    }

    #[Test]
    public function with_the_stage_on_a_student_off_discord_cannot_apply(): void
    {
        VatssaDiscordState::put('presence_at', now()->toIso8601String());
        Http::fake(['api.vatsim.net/*' => Http::response([], 404)]);
        config(['app.mode' => 'division', 'app.owner_code' => 'SSA']);
        $s1 = Rating::factory()->create(['vatsim_rating' => 2, 'name' => 'S1']);
        $this->area->ratings()->attach($s1->id, ['required_vatsim_rating' => 1, 'allow_bundling' => true, 'hour_requirement' => 0, 'queue_length_low' => 0, 'queue_length_high' => 0]);
        $student = User::factory()->create(['rating' => 1, 'division' => 'SSA']);
        $data = ['training_level' => (string) $s1->id, 'training_area' => $this->area->id, 'motivation' => 'I would like to learn.', 'experience' => 3];

        $this->actingAs($student)->post(route('training.store'), $data + ['requirementsAcknowledged' => 1]);
        $this->assertStringContainsString('join the VATSSA Discord', session('errors')?->first() ?? 'no error');
        $this->assertFalse(Training::where('user_id', $student->id)->exists());

        session()->flush();
        DB::table('vatssa_discord_members')->insert(['discord_id' => '1', 'user_id' => $student->id, 'in_server' => true, 'last_seen_at' => now()]);
        $this->actingAs($student)->post(route('training.store'), $data)->assertSessionHasNoErrors();
        $this->assertTrue(Training::where('user_id', $student->id)->exists());
    }

    // Theory and results ---------------------------------------------------------------------

    #[Test]
    public function undoing_an_override_really_goes_back_to_theory(): void
    {
        $training = $this->training(TrainingStatus::IN_QUEUE);
        $this->actingAs($this->staff('admin'));
        $this->post(route('vatssa.training.theory', $training->id), ['state' => 'overridden', 'scope' => 'permanent', 'reason' => 'Wrong student']);
        $this->assertSame(TrainingStatus::PRE_TRAINING, $training->fresh()->status);

        $this->post(route('vatssa.training.theory', $training->id), ['state' => 'clear']);
        $this->assertSame(TrainingStatus::IN_QUEUE, $training->fresh()->status);
        $this->assertFalse(app(VatssaTheory::class)->hasPassed($training->user_id, $this->s2->id));
    }

    #[Test]
    public function an_override_does_not_carry_over_to_new_ratings(): void
    {
        VatssaTheoryExam::create(['rating_id' => $this->s3->id, 'moodle_course_id' => 11, 'moodle_quiz_id' => 101]);
        $training = $this->training(TrainingStatus::IN_QUEUE);
        $admin = $this->staff('admin');
        $theory = app(VatssaTheory::class);
        $theory->setManual($training, VatssaTrainingMeta::OVERRIDDEN, 'permanent', 'Passed elsewhere', $admin);

        $training->ratings()->sync([$this->s3->id]);
        $theory->ratingsChanged($training->fresh(), $admin);

        $this->assertSame(VatssaTrainingMeta::NOT_PASSED, VatssaTrainingMeta::find($training->id)->theory_state);
        $this->assertSame(TrainingStatus::IN_QUEUE, $training->fresh()->status);
        $this->assertTrue($theory->hasPassed($training->user_id, $this->s2->id), 'The S2 pass still counts for S2.');
    }

    #[Test]
    public function a_passed_training_changed_to_a_rating_without_an_exam_waits_for_not_required(): void
    {
        $training = $this->waiting();
        $training->ratings()->sync([$this->s3->id]);
        app(VatssaTheory::class)->ratingsChanged($training->fresh(), null);
        $this->assertSame(TrainingStatus::IN_QUEUE, $training->fresh()->status);
    }

    #[Test]
    public function the_first_row_keeps_the_old_theory_mark(): void
    {
        $training = $this->training(TrainingStatus::PRE_TRAINING, null, ['theory_completed' => true]);
        VatssaTrainingMeta::whereKey($training->id)->delete();

        $meta = VatssaTrainingMeta::for(Training::find($training->id))->fresh();
        $this->assertTrue($meta->theoryDone());
        $this->assertTrue($meta->enrolled, 'The automation does not enrol or email them.');
        $this->assertNotNull($meta->queue_date);
    }

    #[Test]
    public function a_pass_that_arrives_during_the_sync_is_kept(): void
    {
        $training = $this->training(TrainingStatus::IN_QUEUE);
        $flow = app(VatssaTheoryFlow::class);
        $flow->recordAttempt($training->user_id, 100, $this->moodleAttempt(1, false));
        $this->fakeMoodle(function () use ($flow, $training) {
            // The list was read before this pass; its push lands before the sync compares.
            $flow->recordAttempt($training->user_id, 100, $this->moodleAttempt(2, true));

            return [$this->moodleAttempt(1, false)];
        });

        $flow->pullAttempts($training);
        $this->assertTrue((bool) VatssaTheoryResult::where('moodle_attempt_id', 2)->value('passed'));
        $this->assertSame(TrainingStatus::PRE_TRAINING, $training->fresh()->status);
    }

    #[Test]
    public function an_empty_list_deletes_nothing_and_alerts_staff_once(): void
    {
        $training = $this->training(TrainingStatus::IN_QUEUE);
        $flow = app(VatssaTheoryFlow::class);
        $flow->recordAttempt($training->user_id, 100, $this->moodleAttempt(1, false));
        $this->fakeMoodle(fn () => []);

        $flow->pullAttempts($training);
        $flow->pullAttempts($training);
        $this->assertSame(1, VatssaTheoryResult::count());
        $this->assertSame(1, VatssaStaffAlert::where('kind', 'attempts_missing')->count());
    }

    #[Test]
    public function one_short_list_is_not_enough_to_delete_an_attempt(): void
    {
        $training = $this->training(TrainingStatus::IN_QUEUE);
        $flow = app(VatssaTheoryFlow::class);
        $flow->recordAttempt($training->user_id, 100, $this->moodleAttempt(1, false));
        $flow->recordAttempt($training->user_id, 100, $this->moodleAttempt(2, false));
        $reads = 0;
        $this->fakeMoodle(function () use (&$reads) {
            return ++$reads === 1 ? [$this->moodleAttempt(2, false)] : [$this->moodleAttempt(1, false), $this->moodleAttempt(2, false)];
        });

        $flow->pullAttempts($training);
        $this->assertSame(2, VatssaTheoryResult::count());
    }

    #[Test]
    public function an_attempt_never_moves_to_another_member(): void
    {
        $owner = $this->training(TrainingStatus::IN_QUEUE);
        $other = $this->training(TrainingStatus::IN_QUEUE);
        $flow = app(VatssaTheoryFlow::class);
        $flow->recordAttempt($owner->user_id, 100, $this->moodleAttempt(1, true));

        $this->assertNull($flow->recordAttempt($other->user_id, 100, $this->moodleAttempt(1, true)));
        $flow->recordAttempt($other->user_id, 100, ['attempt_id' => 1, 'deleted' => true]);
        $this->assertSame($owner->user_id, (int) VatssaTheoryResult::sole()->user_id);
        $this->assertSame(TrainingStatus::IN_QUEUE, $other->fresh()->status);
        $this->assertSame(1, VatssaStaffAlert::where('kind', 'attempt_owner')->count());
    }

    #[Test]
    public function a_moodle_account_that_belongs_to_someone_else_cannot_be_linked(): void
    {
        $training = $this->training(TrainingStatus::IN_QUEUE);
        $other = User::factory()->create();
        Queue::fake();
        $this->fakeMoodle(fn () => [], username: (string) $other->id);
        $this->actingAs($this->staff('admin'))->post(route('vatssa.training.moodle-link', $training->id), ['moodle_user_id' => 5])->assertSessionHasErrors();
        $this->assertSame(0, DB::table('vatssa_moodle_links')->count());
        Queue::assertNotPushed(VatssaTheoryJob::class, fn ($job) => $job->action === 'sync');
    }

    #[Test]
    public function a_moodle_account_already_linked_to_someone_else_cannot_be_linked(): void
    {
        $training = $this->training(TrainingStatus::IN_QUEUE);
        $other = User::factory()->create();
        Queue::fake();
        $this->fakeMoodle(fn () => []); // its username is nobody's CID, so only the existing link can refuse it
        DB::table('vatssa_moodle_links')->insert(['user_id' => $other->id, 'moodle_user_id' => 6, 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($this->staff('admin'))->post(route('vatssa.training.moodle-link', $training->id), ['moodle_user_id' => 6])
            ->assertRedirect()->assertSessionHasErrors();
        $this->assertSame(0, DB::table('vatssa_moodle_links')->where('user_id', $training->user_id)->count());
        Queue::assertNotPushed(VatssaTheoryJob::class, fn ($job) => $job->action === 'sync');
    }

    #[Test]
    public function one_quiz_belongs_to_one_rating(): void
    {
        $this->actingAs($this->staff('admin'));
        $this->post(route('vatssa.admin.theory-exams.save'), ['rating_id' => $this->s3->id, 'moodle_course_id' => 11, 'moodle_quiz_id' => 100])->assertSessionHasErrors('moodle_quiz_id');
        $this->post(route('vatssa.admin.theory-exams.save'), ['rating_id' => $this->s2->id, 'moodle_course_id' => 12, 'moodle_quiz_id' => 100])->assertSessionHasNoErrors();
    }

    #[Test]
    public function a_pause_is_saved_completely_or_not_at_all(): void
    {
        [$training] = $this->active();
        VatssaTrainingMeta::saving(fn () => throw new \RuntimeException('Data too long'));
        try {
            app(VatssaPause::class)->pause($training, now()->addWeek(), 'Exams', null);
            $this->fail('The save should have failed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Data too long', $e->getMessage());
        } finally {
            VatssaTrainingMeta::flushEventListeners();
        }

        $this->assertNull($training->fresh()->paused_at);
        $this->assertSame(0, $training->activities()->where('type', 'PAUSE')->count());
    }

    #[Test]
    public function the_pause_reason_holds_the_longest_request(): void
    {
        $migration = file_get_contents(database_path('migrations/2026_11_26_100000_vatssa_create_theory_stage.php'));
        $this->assertStringContainsString("string('pause_reason', 1000)", $migration, 'SQLite does not enforce it; MySQL does.');
    }

    // Permissions, privacy and old pages ---------------------------------------------------------

    #[Test]
    public function a_coordinator_cannot_choose_an_impossible_type_or_remove_the_ratings(): void
    {
        $training = $this->waiting();
        $training->user->forceFill(['rating' => 2])->save(); // S1: a Transfer would train S1, not S2
        $this->actingAs($this->staff('pipeline-coordinator'));

        $this->patch(route('training.update.request', $training->id), ['type' => 3, 'ratings' => [$this->s2->id]])->assertSessionHasErrors('type');
        $this->assertSame(1, (int) $training->fresh()->type);
        $this->patch(route('training.update.request', $training->id), ['type' => 1])->assertSessionHasErrors('ratings');
        $this->assertSame(1, $training->ratings()->count());
    }

    #[Test]
    public function a_coordinator_sees_and_handles_only_their_own_areas_requests(): void
    {
        $otherArea = Area::factory()->create();
        [$mine, $myMentor] = $this->active();
        [$theirs, $mentor] = $this->active();
        DB::table('trainings')->where('id', $theirs->id)->update(['area_id' => $otherArea->id]);
        $theirs = $theirs->fresh();
        $own = VatssaRequest::raise($mine, 'exam_ready', 'MY-AREA', $myMentor);
        $foreign = VatssaRequest::raise($theirs, 'exam_ready', 'OTHER-AREA', $mentor);

        $limited = User::factory()->create();
        $limited->roleAssignments()->create(['role' => 'pipeline-coordinator', 'area_id' => $this->area->id]);
        $this->actingAs($limited);
        $this->get('/trainings')->assertOk()->assertSee('MY-AREA')->assertDontSee('OTHER-AREA')->assertDontSee($theirs->user->name);

        $this->post(route('vatssa.requests.done', $foreign->id))->assertForbidden();
        $this->post(route('vatssa.requests.decline', $foreign->id), ['note' => 'Not mine'])->assertForbidden();
        $this->post(route('vatssa.training.request', $theirs->id), ['type' => 'other', 'message' => 'Not mine'])->assertForbidden();
        $this->assertSame('open', $foreign->fresh()->status);
        $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $theirs->fresh()->status);
        $this->post(route('vatssa.requests.done', $own->id))->assertSessionHasNoErrors();
        $this->assertSame(TrainingStatus::AWAITING_EXAM, $mine->fresh()->status);

        // Without an area, the role covers them all.
        $this->actingAs($this->staff('pipeline-coordinator'))->get('/trainings')->assertOk()->assertSee('OTHER-AREA');
        $this->post(route('vatssa.requests.done', $foreign->id))->assertSessionHasNoErrors();
    }

    #[Test]
    public function an_old_dialog_cannot_bring_back_the_old_mentor(): void
    {
        [$training, $old] = $this->active();
        $opened = VatssaTheoryStage::pageState($training);
        $new = $this->staff('mentor');
        $training->mentors()->sync([$new->id => ['expire_at' => now()->addYear()]]);
        $this->actingAs($this->staff('admin'));
        $form = ['status' => TrainingStatus::AWAITING_EXAM->value, 'mentors' => [$old->id]];

        $this->patch(route('training.update.details', $training->id), $form + ['vt_state' => $opened])->assertSessionHasErrors('status');
        $this->assertSame([$new->id], $training->mentors()->pluck('users.id')->all());
        $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $training->fresh()->status);

        $this->get(route('training.show', $training->id))->assertOk()->assertSee('name="vt_state" value="' . VatssaTheoryStage::pageState($training->fresh()) . '"', false);
    }

    #[Test]
    public function upstreams_form_never_changes_the_pause(): void
    {
        [$training, $mentor] = $this->active();
        $this->actingAs($this->staff('admin'));
        $form = ['status' => TrainingStatus::ACTIVE_TRAINING->value, 'mentors' => [$mentor->id]];

        $this->patch(route('training.update.details', $training->id), $form + ['paused_at' => 'on'])->assertSessionHasNoErrors();
        $this->assertNull($training->fresh()->paused_at, 'It cannot start one.');

        app(VatssaPause::class)->pause($training->fresh(), now()->addWeek(), 'Exams', null);
        $this->patch(route('training.update.details', $training->id), $form)->assertSessionHasNoErrors();
        $this->assertNotNull($training->fresh()->paused_at, 'It cannot end one.');
    }

    #[Test]
    public function the_student_does_not_see_the_mentors_emails_or_moodle_errors(): void
    {
        [$training, $mentor] = $this->active();
        VatssaEmailLog::create(['user_id' => $mentor->id, 'training_id' => $training->id, 'to_address' => 'm@example.org', 'subject' => 'PRIVATE-MENTOR-MAIL', 'category' => 'other', 'sent_at' => now()]);
        VatssaEmailLog::create(['user_id' => $training->user_id, 'training_id' => $training->id, 'to_address' => 's@example.org', 'subject' => 'MY-MAIL', 'category' => 'training', 'sent_at' => now()]);
        VatssaTrainingMeta::for($training)->forceFill(['moodle_sync_state' => 'failed', 'moodle_sync_error' => 'PRIVATE-HOST', 'moodle_sync_since' => now()])->save();

        $this->actingAs($training->user->fresh())->get(route('training.show', $training->id))->assertOk()->assertSee('MY-MAIL')->assertDontSee('PRIVATE-');
        $this->actingAs($this->staff('admin'))->get(route('training.show', $training->id))->assertOk()->assertSee('PRIVATE-MENTOR-MAIL')->assertSee('PRIVATE-HOST');
    }

    #[Test]
    public function an_old_page_cannot_take_an_active_training_off_the_priority_list(): void
    {
        $training = $this->waiting();
        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]);
        VatssaTrainingMeta::find($training->id)->forceFill(['mentor_lost_at' => now()->subDays(5)])->save();

        $this->actingAs($this->staff('admin'))->post(route('vatssa.training.priority', $training->id), ['action' => 'remove'])->assertSessionHasErrors();
        $this->assertNotNull(VatssaTrainingMeta::find($training->id)->mentor_lost_at);
    }

    #[Test]
    public function queue_dates_change_only_within_one_waiting_list(): void
    {
        $this->actingAs($this->staff('admin'));
        $inTheory = $this->training(TrainingStatus::IN_QUEUE);
        $this->post(route('vatssa.training.queue-date', $inTheory->id), ['mode' => 'end', 'reason' => 'Old page'])->assertSessionHasErrors();
        $this->assertNull(VatssaTrainingMeta::find($inTheory->id)?->queue_date);

        $waiting = $this->waiting(10);
        $before = VatssaTrainingMeta::find($waiting->id)->queue_date;
        $otherList = $this->waiting();
        $otherList->ratings()->sync([$this->s3->id]);
        foreach ([$inTheory, $otherList] as $target) {
            $this->post(route('vatssa.training.queue-date', $waiting->id), ['mode' => 'before', 'before' => $target->id, 'reason' => 'x-x'])->assertSessionHasErrors();
        }
        $this->post(route('vatssa.training.queue-date', $waiting->id), ['mode' => 'date', 'date' => now()->addWeek()->format('Y-m-d'), 'reason' => 'x-x'])->assertSessionHasErrors('date');
        $this->assertTrue($before->equalTo(VatssaTrainingMeta::find($waiting->id)->queue_date));
    }

    #[Test]
    public function a_refused_reopening_leaves_nothing_on_the_timeline(): void
    {
        $training = $this->training(TrainingStatus::CLOSED_BY_STAFF);
        VatssaDiscordState::put('presence_at', now()->toIso8601String());
        $before = $training->activities()->count();

        $this->actingAs($this->staff('admin'))->patch(route('training.update.details', $training->id), ['status' => TrainingStatus::IN_QUEUE->value])->assertSessionHasErrors('status');
        $this->assertSame(TrainingStatus::CLOSED_BY_STAFF, $training->fresh()->status);
        $this->assertSame($before, $training->activities()->count());
    }

    #[Test]
    public function only_one_person_changes_a_training_at_a_time(): void
    {
        $training = $this->waiting();
        $request = VatssaRequest::raise($training, 'close', 'Stopped', $this->staff('admin'));
        $this->actingAs($this->staff('pipeline-coordinator'));

        // While someone else holds the lock, nothing happens (freezing the clock is not possible in block()).
        $lock = Cache::lock('vatssa-training-' . $training->id, 60);
        $lock->get();
        try {
            $this->post(route('vatssa.requests.done', $request->id), ['closed_reason' => 'Stopped'])->assertSessionHasErrors('training');
        } finally {
            $lock->release();
        }
        $this->assertSame('open', $request->fresh()->status);

        $this->post(route('vatssa.requests.done', $request->id), ['closed_reason' => 'Stopped'])->assertSessionHasNoErrors();
        $this->post(route('vatssa.requests.done', $request->id), ['closed_reason' => 'Stopped'])->assertSessionHasErrors('request');
        Notification::assertSentToTimes($training->user, TrainingClosedNotification::class, 1);
    }

    #[Test]
    public function the_same_pass_seen_twice_is_logged_and_emailed_once(): void
    {
        config(['vatssa.theory_automation' => true]);
        $training = $this->training(TrainingStatus::IN_QUEUE);
        [$push, $sync] = [Training::find($training->id), Training::find($training->id)];
        VatssaTrainingMeta::for($push);
        VatssaTrainingMeta::for($sync); // both have read Not passed
        VatssaTheoryResult::create(['user_id' => $training->user_id, 'rating_id' => $this->s2->id, 'passed' => true, 'source' => 'moodle', 'moodle_attempt_id' => 1]);

        $this->assertTrue(app(VatssaTheory::class)->refresh($push));
        $this->assertFalse(app(VatssaTheory::class)->refresh($sync));
        $this->assertCount(1, Notification::sent($training->user, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'theory_passed'));
    }

    // Moodle enrolment, closures and emails ----------------------------------------------------------

    #[Test]
    public function a_training_without_an_exam_is_enrolled_once_one_is_linked(): void
    {
        config(['vatssa.theory_automation' => true]);
        $training = $this->training(TrainingStatus::IN_QUEUE, $this->s3);
        $calls = [];
        $this->fakeMoodle(fn () => [], $calls);
        $flow = app(VatssaTheoryFlow::class);
        $flow->retry($training);
        $this->assertFalse((bool) VatssaTrainingMeta::find($training->id)->enrolled);
        Notification::assertNotSentTo($training->user, VatssaTemplatedNotification::class);

        VatssaTheoryExam::create(['rating_id' => $this->s3->id, 'moodle_course_id' => 11, 'moodle_quiz_id' => 101]);
        $flow->retry($training->fresh());
        $this->assertTrue((bool) VatssaTrainingMeta::find($training->id)->enrolled);
        $this->assertContains('enrol_manual_enrol_users', $calls);
    }

    #[Test]
    public function a_failed_re_enrolment_is_retried_without_another_email(): void
    {
        config(['vatssa.theory_automation' => true]);
        $training = $this->training(TrainingStatus::IN_QUEUE);
        VatssaTrainingMeta::for($training)->forceFill(['enrolled' => true, 'attempts_reset' => true, 'moodle_sync_state' => 'failed', 'moodle_sync_since' => now()])->save();
        $calls = [];
        $this->fakeMoodle(fn () => [], $calls);

        $this->artisan('vatssa:theory-sync --retry-only')->assertSuccessful();
        $this->assertContains('enrol_manual_enrol_users', $calls);
        $this->assertSame('ok', VatssaTrainingMeta::find($training->id)->moodle_sync_state);
        Notification::assertNotSentTo($training->user, VatssaTemplatedNotification::class);
    }

    #[Test]
    public function changing_an_exam_enrols_the_students_it_affects_again(): void
    {
        config(['vatssa.theory_automation' => true]);
        $training = $this->training(TrainingStatus::IN_QUEUE);
        VatssaTrainingMeta::for($training)->forceFill(['enrolled' => true, 'moodle_sync_state' => 'ok'])->save();
        Queue::fake();
        $this->actingAs($this->staff('admin'))->post(route('vatssa.admin.theory-exams.save'), ['rating_id' => $this->s2->id, 'moodle_course_id' => 99, 'moodle_quiz_id' => 100])->assertSessionHasNoErrors();
        Queue::assertPushed(VatssaTheoryJob::class, fn ($job) => $job->action === 'reenrol' && $job->id === $training->id);
    }

    #[Test]
    public function sync_now_and_a_new_link_work_on_an_enrolled_training(): void
    {
        $training = $this->training(TrainingStatus::IN_QUEUE);
        VatssaTrainingMeta::for($training)->forceFill(['enrolled' => true, 'attempts_reset' => true, 'moodle_sync_state' => 'ok'])->save();
        $calls = [];
        $this->fakeMoodle(fn () => [$this->moodleAttempt(1, false)], $calls);

        app(VatssaTheoryFlow::class)->syncNow($training->fresh());
        $this->assertContains('enrol_manual_enrol_users', $calls);
        $this->assertSame(1, VatssaTheoryResult::count(), 'It reads the attempts.');

        Queue::fake();
        $this->actingAs($this->staff('admin'))->post(route('vatssa.training.moodle-link', $training->id), ['moodle_user_id' => 77])->assertSessionHasNoErrors();
        $this->assertFalse((bool) VatssaTrainingMeta::find($training->id)->enrolled);
        Queue::assertPushed(VatssaTheoryJob::class, fn ($job) => $job->action === 'sync' && $job->id === $training->id);
    }

    #[Test]
    public function a_moodle_login_never_tells_an_active_student_they_are_waiting(): void
    {
        config(['vatssa.theory_automation' => true]);
        [$training] = $this->active();
        $this->fakeMoodle(fn () => []);
        app(VatssaTheoryFlow::class)->moodleLogin($training->user_id);
        Notification::assertNotSentTo($training->user, VatssaTemplatedNotification::class);
    }

    #[Test]
    public function leaving_discord_closes_only_a_member_who_is_still_out_and_tells_the_mentor(): void
    {
        config(['vatssa.theory_automation' => true]);
        [$training, $mentor] = $this->active();
        DB::table('vatssa_discord_members')->insert(['discord_id' => '1', 'user_id' => $training->user_id, 'in_server' => true, 'last_seen_at' => now()]);
        app(VatssaTheoryFlow::class)->discordLeft($training->user_id);
        $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $training->fresh()->status, 'They are back.');

        DB::table('vatssa_discord_members')->update(['in_server' => false]);
        app(VatssaTheoryFlow::class)->discordLeft($training->user_id);
        $this->assertSame(TrainingStatus::CLOSED_BY_SYSTEM, $training->fresh()->status);
        $this->assertSame(0, $training->mentors()->count());
        $this->assertCount(1, Notification::sent($mentor, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'mentor_released'));
    }

    #[Test]
    public function losing_the_mentor_settles_an_activity_check(): void
    {
        foreach (['button', 'watch'] as $how) {
            [$training, $mentor] = $this->active();
            $check = TrainingInterest::create(['training_id' => $training->id, 'key' => 'key-' . $how, 'deadline' => now()->addDay(), 'expired' => InterestStatus::NOT_EXPIRED]);
            if ($how === 'button') {
                $this->actingAs($this->staff('admin'))->post(route('vatssa.training.mentor-lost', $training->id), ['mentors' => [$mentor->id], 'reason' => 'left'])->assertSessionHasNoErrors();
                $this->assertSame(InterestStatus::CLOSED, $check->fresh()->expired, 'At once, so a new mentor does not bring it back.');
            } else {
                $training->mentors()->detach();
                $check->forceFill(['deadline' => now()->subDay()])->save();
                $this->artisan('vatssa:interest-watch')->assertSuccessful();
            }
            $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $training->fresh()->status, $how);
            $this->assertSame(InterestStatus::CLOSED, $check->fresh()->expired, $how);
        }
    }

    #[Test]
    public function each_rating_gets_its_own_upgrade_request(): void
    {
        [$training, $mentor] = $this->active();
        $this->assertNotNull(VatssaRequest::raise($training, 'rating_upgrade', 'S2', $mentor, ['rating_id' => $this->s2->id]));
        $this->assertNotNull(VatssaRequest::raise($training, 'rating_upgrade', 'S3', $mentor, ['rating_id' => $this->s3->id]));
        $this->assertNull(VatssaRequest::raise($training, 'rating_upgrade', 'S3 again', $mentor, ['rating_id' => $this->s3->id]));
    }

    // Daniël's process -----------------------------------------------------------------------------

    #[Test]
    public function refresh_transfer_and_familiarisation_finish_on_the_mentors_ok_with_an_optional_checkout(): void
    {
        $admin = $this->staff('admin');
        $complete = fn (Training $t) => $this->actingAs($admin)->patch(route('training.update.details', $t->id),
            ['status' => TrainingStatus::COMPLETED->value, 'mentors' => $t->mentors->pluck('id')->all()]);

        foreach ([2, 3, 5] as $type) {
            [$training, $mentor] = $this->active();
            DB::table('trainings')->where('id', $training->id)->update(['type' => $type]);
            $training = $training->fresh();

            $this->assertSame(['complete_ok', 'exam_ready', 'loa', 'other'], collect(VatssaRequest::raisableTypes($training, $mentor))->sort()->values()->all(), "type $type: no solo, and the mentor records Ready to complete");
            $this->actingAs($mentor)->post(route('vatssa.training.request', $training->id), ['type' => 'solo', 'message' => 'Please'])->assertForbidden();
            $this->actingAs($admin)->get(route('training.show', $training->id))->assertOk()
                ->assertSee('Arrange a checkout')->assertSee('Ready for checkout') // Complete appears only after the mentor's Ready to complete
                ->assertDontSee('Mark ready for exam')->assertDontSee('Grant solo endorsement</a>', false);
            $this->actingAs($training->user->fresh())->get(route('training.show', $training->id))->assertOk()->assertDontSee(VatssaRequest::MENTOR_ASKS);
            $this->get(route('vatssa.my-training'))->assertOk()->assertDontSee(VatssaRequest::MENTOR_ASKS)
                ->assertDontSee('>Exam</li>', false)->assertDontSee('>Checkout</li>', false);

            // A checkout can still be arranged and recorded. It upgrades nothing, and failing it does not decide for the mentor.
            DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::AWAITING_EXAM->value]);
            $this->get(route('vatssa.my-training'))->assertOk()->assertSee('Next: your checkout.')->assertSee('>Checkout</li>', false);
            TrainingExamination::factory()->create(['training_id' => $training->id, 'result' => 'PASSED', 'examination_date' => now()]);
            $this->assertSame(0, VatssaRequest::where('training_id', $training->id)->where('type', 'rating_upgrade')->count());
            TrainingExamination::factory()->create(['training_id' => $training->id, 'result' => 'FAILED', 'examination_date' => now()]);
            $this->actingAs($admin)->get(route('training.show', $training->id))->assertOk()->assertSee('the latest checkout report says failed');
            $complete($training->fresh())->assertSessionHasNoErrors();
            $this->assertSame(TrainingStatus::COMPLETED, $training->fresh()->status, "type $type, after a checkout");

            // Straight from Active training, with no report; but never without a mentor.
            [$noCheckout] = $this->active();
            DB::table('trainings')->where('id', $noCheckout->id)->update(['type' => $type]);
            $mentors = $noCheckout->mentors()->pluck('users.id')->all();
            $noCheckout->mentors()->detach();
            $complete($noCheckout->fresh())->assertSessionHasErrors('status');
            $this->post(route('training.action.complete', $noCheckout->id));
            $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $noCheckout->fresh()->status);
            $noCheckout->mentors()->attach($mentors, ['expire_at' => now()->addYear()]);
            session()->flush();
            // Only once the mentor has said so in CC (2 Dec).
            $complete($noCheckout->fresh())->assertSessionHasErrors('status');
            session()->flush();
            VatssaRequest::raise($noCheckout->fresh(), 'complete_ok', 'Ready', User::find($mentors[0]));
            $complete($noCheckout->fresh())->assertSessionHasNoErrors();
            $this->assertSame(TrainingStatus::COMPLETED, $noCheckout->fresh()->status, "type $type, no checkout");
        }
        $this->assertSame(2, VatssaRequest::where('type', 'visiting_endorsement')->count(), 'Once for each completed Familiarisation.');
    }

    #[Test]
    public function standard_and_fast_track_still_need_awaiting_exam_and_a_passed_report(): void
    {
        foreach ([1, 4] as $type) {
            [$training, $mentor] = $this->active();
            DB::table('trainings')->where('id', $training->id)->update(['type' => $type]);
            $training = $training->fresh();
            $this->actingAs($this->staff('admin'))->patch(route('training.update.details', $training->id),
                ['status' => TrainingStatus::COMPLETED->value, 'mentors' => [$mentor->id]])->assertSessionHasErrors('status');
            session()->flush();
            $this->assertContains('solo', VatssaRequest::raisableTypes($training, $mentor));

            DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::AWAITING_EXAM->value]);
            $this->assertFalse(VatssaTheoryStage::canComplete($training->fresh(), whole: true));
            TrainingExamination::factory()->create(['training_id' => $training->id, 'result' => 'PASSED', 'examination_date' => now()]);
            $this->assertTrue(VatssaTheoryStage::canComplete($training->fresh(), whole: true));
            $this->assertSame(1, VatssaRequest::where('training_id', $training->id)->where('type', 'rating_upgrade')->count());
            $this->actingAs($training->user->fresh())->get(route('vatssa.my-training'))->assertOk()->assertSee('Next: your exam.');
        }
    }

    // Going live -----------------------------------------------------------------------------------

    #[Test]
    public function the_backfill_follows_the_go_live_rules(): void
    {
        config(['vatssa.theory_stage' => false]);
        $mentor = $this->staff('mentor');
        $pass = fn (Training $t, string $when) => VatssaTheoryResult::create(['user_id' => $t->user_id, 'rating_id' => $this->s2->id, 'passed' => true,
            'finished_at' => Carbon::parse($when), 'source' => 'moodle', 'moodle_attempt_id' => random_int(1000, 999999), 'moodle_quiz_id' => 100]);

        // Rule 1: Pre-training without theory goes to the Theory stage; a mentor it has is taken off.
        $noTheory = $this->training(TrainingStatus::PRE_TRAINING);
        $noTheoryMentor = $this->training(TrainingStatus::PRE_TRAINING);
        $noTheoryMentor->mentors()->attach($mentor->id, ['expire_at' => now()->addYear()]);
        // Rule 2: theory done (a pass, or the old tick) is the waiting list, by the later of application and theory.
        $passed = $this->training(TrainingStatus::IN_QUEUE, null, ['created_at' => now()->subDays(60)]);
        $pass($passed, now()->subDays(20)->toDateTimeString());
        $ticked = $this->training(TrainingStatus::PRE_TRAINING, null, ['created_at' => now()->subDays(40), 'theory_completed' => true]);
        $withMentor = $this->training(TrainingStatus::PRE_TRAINING, null, ['theory_completed' => true]);
        $withMentor->mentors()->attach($mentor->id, ['expire_at' => now()->addYear()]);
        // Rule 3: on the waiting list and had a mentor before.
        $hadMentor = $this->training(TrainingStatus::PRE_TRAINING, null, ['theory_completed' => true]);
        TrainingActivityController::create($hadMentor->id, 'MENTOR', $mentor->id, null);
        TrainingActivityController::create($hadMentor->id, 'MENTOR', null, $mentor->id);
        // Rules 4 and 5: in training without a mentor, and without any theory record.
        $lost = $this->training(TrainingStatus::ACTIVE_TRAINING);
        $exam = $this->training(TrainingStatus::AWAITING_EXAM);
        $exam->mentors()->attach($mentor->id, ['expire_at' => now()->addYear()]);
        VatssaTrainingMeta::query()->delete();

        $this->artisan('vatssa:theory-backfill --dry-run')->assertSuccessful();
        $this->assertSame(0, VatssaTrainingMeta::count(), 'The dry run changes nothing.');
        $this->assertSame(1, $noTheoryMentor->mentors()->count());

        $this->artisan('vatssa:theory-backfill')->assertSuccessful();
        $meta = fn (Training $t) => VatssaTrainingMeta::find($t->id);

        $this->assertSame(TrainingStatus::IN_QUEUE, $noTheory->fresh()->status);
        $this->assertSame(VatssaTrainingMeta::NOT_PASSED, $meta($noTheory)->theory_state);
        $this->assertSame(VatssaTrainingMeta::BACKFILLED, $meta($noTheory)->theory_state_reason, 'Enrolled later without an email.');
        $this->assertSame(TrainingStatus::IN_QUEUE, $noTheoryMentor->fresh()->status);
        $this->assertSame(0, $noTheoryMentor->mentors()->count());

        $this->assertSame(TrainingStatus::PRE_TRAINING, $passed->fresh()->status);
        $this->assertSame(VatssaTrainingMeta::PASSED, $meta($passed)->theory_state);
        $this->assertSame(now()->subDays(20)->toDateString(), $meta($passed)->queue_date->toDateString(), 'Theory after applying: the theory date.');
        $this->assertSame(VatssaTrainingMeta::OVERRIDDEN, $meta($ticked)->theory_state);
        $this->assertSame(now()->subDays(40)->toDateString(), $meta($ticked)->queue_date->toDateString(), 'A tick with no date counts from the application.');
        $this->assertNull($meta($ticked)->mentor_lost_at);
        $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $withMentor->fresh()->status);
        $this->assertSame(1, $withMentor->mentors()->count());

        $this->assertNotNull($meta($hadMentor)->mentor_lost_at);
        $this->assertTrue(VatssaPipelines::isPriority($hadMentor->fresh()));
        $this->assertFalse(VatssaPipelines::waitingList('S2')->contains('id', $hadMentor->id));
        $this->assertTrue(VatssaPipelines::waitingList('S2')->contains('id', $ticked->id));

        $this->assertSame(VatssaTrainingMeta::OVERRIDDEN, $meta($lost)->theory_state);
        $this->assertTrue(VatssaPipelines::isPriority($lost->fresh()));
        $this->assertSame(VatssaTrainingMeta::OVERRIDDEN, $meta($exam)->theory_state);
        $this->assertNull($meta($exam)->mentor_lost_at);

        Notification::assertNothingSent();

        // Once the stage is on it refuses, so it can never undo what happened since.
        config(['vatssa.theory_stage' => true]);
        $this->artisan('vatssa:theory-backfill')->assertFailed();
        $this->artisan('vatssa:theory-backfill --dry-run')->assertSuccessful();
    }

    #[Test]
    public function the_backfill_keeps_an_earlier_row_and_its_overrides(): void
    {
        config(['vatssa.theory_stage' => false]);
        $early = $this->training(TrainingStatus::IN_QUEUE);
        VatssaTrainingMeta::for($early)->forceFill(['discord_override_by' => 1])->save();
        $done = $this->training(TrainingStatus::IN_QUEUE);
        VatssaTrainingMeta::for($done)->forceFill(['theory_state' => VatssaTrainingMeta::NOT_REQUIRED, 'theory_state_reason' => 'ATC instructor', 'queue_date' => now()->subDays(9)])->save();

        $this->artisan('vatssa:theory-backfill')->assertSuccessful();
        $this->artisan('vatssa:theory-backfill')->assertSuccessful();

        $this->assertSame(VatssaTrainingMeta::BACKFILLED, VatssaTrainingMeta::find($early->id)->theory_state_reason);
        $this->assertSame(1, (int) VatssaTrainingMeta::find($early->id)->discord_override_by);
        $this->assertSame(VatssaTrainingMeta::NOT_REQUIRED, VatssaTrainingMeta::find($done->id)->theory_state);
        $this->assertSame('ATC instructor', VatssaTrainingMeta::find($done->id)->theory_state_reason);
        $this->assertSame(now()->subDays(9)->toDateString(), VatssaTrainingMeta::find($done->id)->queue_date->toDateString());
        $this->assertSame(TrainingStatus::PRE_TRAINING, $done->fresh()->status);
    }

    // Review fixes, 2 December ---------------------------------------------------------------------

    #[Test]
    public function pseudonymising_a_member_strips_their_emails_and_moodle_link(): void
    {
        $training = $this->training(TrainingStatus::IN_QUEUE);
        $student = $training->user;
        $mentor = $this->staff('mentor');
        VatssaEmailLog::create(['user_id' => $student->id, 'training_id' => $training->id, 'to_address' => 'real@example.org', 'subject' => 'Training request received', 'body' => 'Hi Real', 'category' => 'training', 'sent_at' => now()]);
        VatssaEmailLog::create(['user_id' => $mentor->id, 'training_id' => $training->id, 'to_address' => 'mentor@example.org', 'subject' => 'You are no longer mentoring Real Name', 'body' => null, 'category' => 'other', 'sent_at' => now()]);
        DB::table('vatssa_moodle_links')->insert(['user_id' => $student->id, 'moodle_user_id' => 77, 'created_at' => now(), 'updated_at' => now()]);
        VatssaTheoryResult::create(['user_id' => $student->id, 'rating_id' => $this->s2->id, 'passed' => true, 'finished_at' => now(), 'source' => 'moodle', 'moodle_attempt_id' => 501]);

        $student->email = VatssaDiscordSyncController::PSEUDONYMISED_EMAIL;
        $student->save();

        $own = VatssaEmailLog::where('user_id', $student->id)->first();
        $this->assertSame('removed', $own->to_address);
        $this->assertNull($own->body);
        $this->assertSame('Training request received', $own->subject);
        $this->assertStringNotContainsString('Real', VatssaEmailLog::where('user_id', $mentor->id)->first()->subject);
        $this->assertSame('mentor@example.org', VatssaEmailLog::where('user_id', $mentor->id)->first()->to_address);
        $this->assertFalse(DB::table('vatssa_moodle_links')->where('user_id', $student->id)->exists());
        $this->assertSame(1, VatssaTheoryResult::where('user_id', $student->id)->count(), 'Results stay with the pseudonymised training record.');
    }

    #[Test]
    public function deleting_a_member_removes_their_theory_data(): void
    {
        $training = $this->training(TrainingStatus::PRE_TRAINING);
        $student = $training->user;
        $other = $this->waiting();
        VatssaTrainingMeta::for($training)->forceFill(['theory_state' => VatssaTrainingMeta::OVERRIDDEN, 'theory_state_reason' => 'Staff note'])->save();
        VatssaEmailLog::create(['user_id' => $student->id, 'training_id' => $training->id, 'to_address' => 'real@example.org', 'subject' => 'x', 'body' => 'Hi', 'category' => 'training', 'sent_at' => now()]);
        VatssaTheoryResult::create(['user_id' => $student->id, 'rating_id' => $this->s2->id, 'passed' => true, 'finished_at' => now(), 'source' => 'moodle', 'moodle_attempt_id' => 502]);
        VatssaRequest::raise($training, 'other', 'Check their availability', $this->staff('pipeline-coordinator'));
        DB::table('vatssa_moodle_links')->insert(['user_id' => $student->id, 'moodle_user_id' => 78, 'created_at' => now(), 'updated_at' => now()]);
        VatssaStaffAlert::create(['kind' => 'x', 'message' => 'Someone (CID ' . $student->id . ') left.', 'payload' => [], 'state' => 'sent']);

        $student->delete();

        $this->assertSame(0, VatssaEmailLog::where('user_id', $student->id)->count());
        $this->assertSame(0, VatssaTheoryResult::where('user_id', $student->id)->count());
        $this->assertSame(0, VatssaRequest::where('user_id', $student->id)->count());
        $this->assertNull(VatssaTrainingMeta::find($training->id));
        $this->assertFalse(DB::table('vatssa_moodle_links')->where('user_id', $student->id)->exists());
        $this->assertSame(0, VatssaStaffAlert::where('message', 'like', '%CID ' . $student->id . '%')->count());
        $this->assertNotNull(VatssaTrainingMeta::find($other->id), 'Other members are untouched.');
    }

    #[Test]
    public function completing_a_training_does_not_email_the_mentor_that_they_were_released(): void
    {
        config(['vatssa.theory_automation' => true]);
        [$training, $mentor] = $this->active();
        DB::table('trainings')->where('id', $training->id)->update(['type' => VatssaTrainingRules::REFRESH]);
        VatssaRequest::raise($training->fresh(), 'complete_ok', 'Ready', $mentor);

        $this->actingAs($this->staff('atc-training-manager'))->post(route('training.action.complete', $training->id))->assertSessionHasNoErrors();

        $this->assertSame(TrainingStatus::COMPLETED, $training->fresh()->status);
        $this->assertSame(0, $training->mentors()->count());
        Notification::assertNotSentTo($mentor, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'mentor_released');
    }

    #[Test]
    public function closing_a_training_early_still_tells_the_mentor_why(): void
    {
        config(['vatssa.theory_automation' => true]);
        [$training, $mentor] = $this->active();
        app(VatssaTheory::class)->moveStatus($training, TrainingStatus::CLOSED_BY_SYSTEM, null, 'Left the VATSSA Discord');

        $sent = Notification::sent($mentor, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'mentor_released');
        $this->assertCount(1, $sent);
        $this->assertSame('The training was closed: Left the VATSSA Discord.', $sent->first()->vars['reason']);
    }

    #[Test]
    public function a_new_training_leaves_an_unlimited_exam_unlimited(): void
    {
        config(['vatssa.theory_automation' => true]);
        $calls = [];
        Http::fake(['moodle.test/*' => function (HttpRequest $request) use (&$calls) {
            $calls[] = $request['wsfunction'];

            return match ($request['wsfunction']) {
                'core_user_get_users_by_field' => Http::response([['id' => 5, 'username' => 'x']]),
                'local_vatssa_get_exam_attempts' => Http::response(['attempts' => [], 'attempts_allowed' => 0, 'attempts_used' => 2]),
                default => Http::response(null),
            };
        }]);

        app(VatssaEnrolment::class)->enrol($this->training(TrainingStatus::IN_QUEUE), resetAttempts: true);

        $this->assertContains('enrol_manual_enrol_users', $calls);
        $this->assertNotContains('local_vatssa_set_user_attempts', $calls);
    }

    #[Test]
    public function the_hours_check_does_not_call_vatsim_while_vatsim_asks_to_wait(): void
    {
        DB::table('area_rating')->updateOrInsert(['area_id' => $this->area->id, 'rating_id' => $this->s2->id], ['hour_requirement' => 50]);
        Http::fake(['api.vatsim.net/*' => Http::response(null, 429, ['Retry-After' => '120'])]);

        $this->assertNull(VatssaTrainingRules::hoursProblem(User::factory()->create(), collect([$this->s2]), $this->area->id), 'Unchecked, never blocked.');
        $this->assertTrue(app(VatssaVatsimFacts::class)->held(), 'The 429 holds every VATSIM call.');
        Http::assertSentCount(1);

        VatssaTrainingRules::hoursProblem(User::factory()->create(), collect([$this->s2]), $this->area->id);
        Http::assertSentCount(1);
        VatssaTheoryStage::$pendingHoursOverride = null;
    }

    #[Test]
    public function a_double_click_on_a_theory_override_sends_one_email(): void
    {
        config(['vatssa.theory_automation' => true]);
        $training = $this->training(TrainingStatus::IN_QUEUE);
        $atm = $this->staff('atc-training-manager');
        $send = fn () => $this->actingAs($atm)->post(route('vatssa.training.theory', $training->id), ['state' => 'overridden', 'scope' => 'training', 'reason' => 'Instructor']);

        $send()->assertSessionHasNoErrors();
        $send();

        $this->assertCount(1, Notification::sent($training->user, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'theory_passed'));
    }

    // The 2 December decisions -----------------------------------------------------------------------

    #[Test]
    public function fss_finishes_on_the_mentors_ok_like_refresh(): void
    {
        $fss = Rating::factory()->create(['vatsim_rating' => null, 'name' => 'FSS']);
        $training = $this->training(TrainingStatus::ACTIVE_TRAINING, $fss);

        $this->assertTrue(VatssaTrainingRules::mentorFinishes($training));
        $this->assertFalse(VatssaTrainingRules::mentorFinishes($this->training(TrainingStatus::ACTIVE_TRAINING)));
    }

    #[Test]
    public function the_mentor_records_ready_to_complete_before_staff_complete_on_their_ok(): void
    {
        [$training, $mentor] = $this->active();
        DB::table('trainings')->where('id', $training->id)->update(['type' => VatssaTrainingRules::REFRESH]);
        $training = $training->fresh();

        $this->assertFalse(VatssaTheoryStage::canComplete($training, whole: true), 'No OK in CC yet.');
        $this->assertContains('complete_ok', VatssaRequest::raisableTypes($training, $mentor));
        $this->assertNotContains('complete_ok', VatssaRequest::raisableTypes($training, $this->staff('pipeline-coordinator')), 'Only the mentor records it.');

        $this->actingAs($mentor)->post(route('vatssa.training.request', $training->id), ['type' => 'complete_ok', 'message' => 'Ready'])->assertSessionHasNoErrors();
        $this->assertTrue(VatssaTheoryStage::canComplete($training->fresh(), whole: true));

        $request = VatssaRequest::where('training_id', $training->id)->where('type', 'complete_ok')->firstOrFail();
        $this->actingAs($this->staff('atc-training-manager'))->post(route('vatssa.requests.done', $request->id))->assertSessionHasNoErrors();
        $this->assertSame(TrainingStatus::COMPLETED, $training->fresh()->status);
        $this->assertSame(VatssaRequest::DONE, $request->fresh()->status);
    }

    #[Test]
    public function s1_has_no_solo_and_awaiting_exam_does(): void
    {
        $s1 = Rating::factory()->create(['vatsim_rating' => 2, 'name' => 'S1']);
        [$training, $mentor] = $this->active();
        $this->assertTrue(VatssaTrainingRules::soloAllowed($training));

        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::AWAITING_EXAM->value]);
        $this->assertTrue(VatssaTrainingRules::soloAllowed($training->fresh()), 'A solo can bridge to the exam date.');
        $this->assertContains('solo', VatssaRequest::raisableTypes($training->fresh(), $mentor));

        $training->ratings()->sync([$s1->id]);
        $this->assertFalse(VatssaTrainingRules::soloAllowed($training->fresh()));
        $this->assertNotContains('solo', VatssaRequest::raisableTypes($training->fresh(), $mentor));
    }

    #[Test]
    public function a_solo_request_has_no_done_and_closes_when_the_solo_is_issued(): void
    {
        [$training, $mentor] = $this->active();
        $request = VatssaRequest::raise($training, 'solo', 'Ready for the tower', $mentor);
        $atm = $this->staff('atc-training-manager');

        $this->actingAs($atm)->post(route('vatssa.requests.done', $request->id))->assertSessionHasErrors();
        $this->assertSame(VatssaRequest::OPEN, $request->fresh()->status);

        $this->actingAs($atm);
        Endorsement::factory()->create(['user_id' => $training->user_id, 'type' => 'SOLO', 'valid_to' => now()->addDays(30)]);
        $this->assertSame(VatssaRequest::DONE, $request->fresh()->status);
    }

    #[Test]
    public function a_visiting_endorsement_request_is_done_only_by_those_who_grant_one_and_only_once_it_exists(): void
    {
        $training = $this->training(TrainingStatus::COMPLETED, null, ['type' => VatssaTrainingRules::FAMILIARISATION]);
        $request = VatssaRequest::raise($training, 'visiting_endorsement', 'Create it', null);

        $this->actingAs($this->staff('pipeline-coordinator'))->post(route('vatssa.requests.done', $request->id))->assertSessionHasErrors();
        $atm = $this->staff('atc-training-manager');
        $this->actingAs($atm)->post(route('vatssa.requests.done', $request->id))->assertSessionHasErrors();
        $this->assertSame(VatssaRequest::OPEN, $request->fresh()->status);

        $visiting = Endorsement::factory()->create(['user_id' => $training->user_id, 'type' => 'VISITING']);
        $visiting->ratings()->attach($this->s2->id);
        $this->actingAs($atm)->post(route('vatssa.requests.done', $request->id))->assertSessionHasNoErrors();
        $this->assertSame(VatssaRequest::DONE, $request->fresh()->status);
    }

    #[Test]
    public function awaiting_exam_cannot_be_paused_and_a_pause_ends_the_solo(): void
    {
        [$training] = $this->active();
        $coordinator = $this->staff('pipeline-coordinator');
        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::AWAITING_EXAM->value]);

        $this->actingAs($coordinator)->post(route('vatssa.training.pause', $training->id), ['until' => now()->addDays(10)->format('Y-m-d'), 'reason' => 'Exams'])
            ->assertSessionHasErrors();
        $this->assertNull($training->fresh()->paused_at);
        $this->assertStringContainsString('Mark not ready for exam', app(VatssaPause::class)->whyNot($training->fresh()));

        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::ACTIVE_TRAINING->value]);
        $solo = Endorsement::factory()->create(['user_id' => $training->user_id, 'type' => 'SOLO', 'valid_to' => now()->addDays(30)]);
        $this->actingAs($coordinator)->post(route('vatssa.training.pause', $training->id), ['until' => now()->addDays(10)->format('Y-m-d'), 'reason' => 'Exams'])
            ->assertSessionHasNoErrors();
        $this->assertNotNull($training->fresh()->paused_at);
        $this->assertTrue((bool) $solo->fresh()->revoked);
    }

    #[Test]
    public function an_override_is_always_permanent(): void
    {
        $training = $this->training(TrainingStatus::IN_QUEUE);
        $this->actingAs($this->staff('atc-training-manager'))
            ->post(route('vatssa.training.theory', $training->id), ['state' => 'overridden', 'scope' => 'training', 'reason' => 'Instructor'])
            ->assertSessionHasNoErrors();

        $this->assertSame('permanent', VatssaTrainingMeta::find($training->id)->override_scope);
        $this->assertTrue(app(VatssaTheory::class)->hasPassed($training->user_id, $this->s2->id));
    }

    #[Test]
    public function the_queue_date_is_the_day_theory_was_passed_and_an_undo_does_not_keep_the_old_one(): void
    {
        $training = $this->training(TrainingStatus::IN_QUEUE, null, ['created_at' => now()->subDays(30)]);
        VatssaTheoryResult::create(['user_id' => $training->user_id, 'rating_id' => $this->s2->id, 'passed' => true, 'finished_at' => now()->subDays(10),
            'source' => 'moodle', 'moodle_attempt_id' => 601, 'moodle_quiz_id' => 100]);
        app(VatssaTheory::class)->refresh($training);
        $this->assertSame(now()->subDays(10)->toDateString(), VatssaTrainingMeta::find($training->id)->queue_date->toDateString(), 'The day of the pass.');

        $other = $this->training(TrainingStatus::IN_QUEUE, null, ['created_at' => now()->subDays(30)]);
        $atm = $this->staff('atc-training-manager');
        $this->actingAs($atm)->post(route('vatssa.training.theory', $other->id), ['state' => 'overridden', 'reason' => 'Instructor']);
        VatssaTrainingMeta::whereKey($other->id)->update(['queue_date' => now()->subDays(25)]);
        VatssaTheoryResult::create(['user_id' => $other->user_id, 'rating_id' => $this->s2->id, 'passed' => true, 'finished_at' => now()->subDays(2),
            'source' => 'moodle', 'moodle_attempt_id' => 602, 'moodle_quiz_id' => 100]);

        $this->actingAs($atm)->post(route('vatssa.training.theory', $other->id), ['state' => 'clear'])->assertSessionHasNoErrors();
        $this->assertSame(now()->subDays(2)->toDateString(), VatssaTrainingMeta::find($other->id)->queue_date->toDateString(), 'Not the override\'s date.');
    }

    #[Test]
    public function on_the_same_queue_date_whose_theory_was_done_first_goes_first_then_who_applied_first(): void
    {
        $day = now()->subDays(5)->startOfDay();
        $later = $this->waiting();
        $earlier = $this->waiting();
        VatssaTrainingMeta::whereKey($later->id)->update(['queue_date' => $day, 'theory_state_at' => $day->copy()->addHours(5)]);
        VatssaTrainingMeta::whereKey($earlier->id)->update(['queue_date' => $day, 'theory_state_at' => $day->copy()->addHour()]);

        $this->assertSame([$earlier->id, $later->id], VatssaPipelines::waitingList('S2')->pluck('id')->all());
    }

    #[Test]
    public function reopening_tells_the_student_twice_when_the_theory_is_done(): void
    {
        config(['vatssa.theory_automation' => true]);
        $training = $this->waiting();
        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::CLOSED_BY_STAFF->value]);
        Notification::fake();

        $training->fresh()->update(['status' => TrainingStatus::PRE_TRAINING->value]);

        $keys = Notification::sent($training->user, VatssaTemplatedNotification::class)->pluck('key')->all();
        $this->assertSame(['reopened', 'theory_already_passed'], $keys);
    }

    #[Test]
    public function a_new_mentor_gets_the_student_vatssas_email_not_upstreams(): void
    {
        config(['vatssa.theory_automation' => true]);
        $training = $this->waiting();
        $mentor = $this->staff('mentor');
        $training->mentors()->attach($mentor->id, ['expire_at' => now()->addYear()]);

        app(VatssaTheory::class)->mentorsChanged($training->fresh(), null, []);

        $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $training->fresh()->status);
        $sent = Notification::sent($training->user, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'mentor_assigned');
        $this->assertCount(1, $sent);
        $this->assertSame($mentor->name, $sent->first()->vars['mentor']);
    }

    #[Test]
    public function check_activity_sends_vatssas_email_with_a_confirm_button(): void
    {
        config(['vatssa.theory_automation' => true]);
        [$training] = $this->active();

        $this->actingAs($this->staff('pipeline-coordinator'))->post(route('vatssa.training.interest', $training->id))->assertSessionHasNoErrors();

        $sent = Notification::sent($training->user, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'activity_check');
        $this->assertCount(1, $sent);
        $interest = TrainingInterest::where('training_id', $training->id)->firstOrFail();
        $this->assertSame([route('training.confirm.interest', ['training' => $training->id, 'key' => $interest->key]), 'Yes, I want to continue'], $sent->first()->button);
        $this->assertNotSame('', $sent->first()->vars['deadline']);
        Notification::assertNotSentTo($training->user, TrainingInterestNotification::class);
    }

    #[Test]
    public function my_training_tells_the_student_where_they_stand(): void
    {
        [$training] = $this->active();
        $student = $training->user;
        TrainingExamination::factory()->create(['training_id' => $training->id, 'result' => 'FAILED', 'examination_date' => now()->subDay()]);
        $this->actingAs($student)->get(route('vatssa.my-training'))->assertOk()->assertSee('Your exam was not passed this time.');

        $training->mentors()->detach();
        VatssaTrainingMeta::whereKey($training->id)->update(['mentor_lost_at' => now()]);
        $this->actingAs($student)->get(route('vatssa.my-training'))->assertOk()->assertSee('You are on the priority list.');

        $refresh = $this->training(TrainingStatus::IN_QUEUE);
        DB::table('trainings')->where('id', $refresh->id)->update(['type' => VatssaTrainingRules::REFRESH]);
        $this->actingAs($refresh->user)->get(route('vatssa.my-training'))->assertOk()->assertSee('You can go straight to the');

        $passed = $this->training(TrainingStatus::COMPLETED);
        DB::table('trainings')->where('id', $passed->id)->update(['closed_at' => now()]);
        TrainingExamination::factory()->create(['training_id' => $passed->id, 'result' => 'PASSED', 'examination_date' => now()]);
        $this->actingAs($passed->user)->get(route('vatssa.my-training'))->assertOk()
            ->assertSee('Congratulations, you passed.')->assertSee('7 days after this training was completed');
    }

    #[Test]
    public function the_theory_seeder_fills_every_state(): void
    {
        $this->seed(\Database\Seeders\VatssaTheorySeeder::class);

        $this->assertGreaterThan(0, VatssaTrainingMeta::where('theory_state', VatssaTrainingMeta::PASSED)->count());
        $this->assertGreaterThan(0, VatssaTrainingMeta::whereNotNull('mentor_lost_at')->count());
        $this->assertSame(1, VatssaRequest::where('type', 'complete_ok')->count());
    }
}
