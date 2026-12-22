<?php

namespace Tests\Feature;

use App\Helpers\InterestStatus;
use App\Helpers\TaskStatus;
use App\Helpers\TrainingStatus;
use App\Http\Controllers\TrainingActivityController;
use App\Http\Controllers\VatssaDiscordSyncController;
use App\Jobs\VatssaTheoryJob;
use App\Models\Area;
use App\Models\Endorsement;
use App\Models\Position;
use App\Models\Rating;
use App\Models\Task;
use App\Models\Training;
use App\Models\TrainingExamination;
use App\Models\TrainingInterest;
use App\Models\User;
use App\Models\VatssaEmailLog;
use App\Models\VatssaGroup;
use App\Models\VatssaGroupMember;
use App\Models\VatssaNoShow;
use App\Models\VatssaQueueDateChange;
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
use App\Services\VatssaMessageTemplates;
use App\Services\VatssaNoShows;
use App\Services\VatssaPause;
use App\Services\VatssaPipelines;
use App\Services\VatssaTheory;
use App\Services\VatssaTheoryFlow;
use App\Services\VatssaTheoryStage;
use App\Services\VatssaTrainingMail;
use App\Services\VatssaTrainingRules;
use App\Services\VatssaVatsimFacts;
use App\Tasks\Types\Custom;
use Database\Seeders\VatssaTheorySeeder;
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
        // Admins only (6 Dec): the ATC Training Manager keeps the other theory overrides but not this.
        $this->actingAs($this->staff('atc-training-manager'))->post(route('vatssa.training.moodle-link', $training->id), ['moodle_user_id' => 5])->assertForbidden();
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
        $training->user->forceFill(['rating' => 2])->save(); // an S1 VATSSA member: Familiarisation is for other divisions, S3 up
        $this->actingAs($this->staff('pipeline-coordinator'));

        $this->patch(route('training.update.request', $training->id), ['type' => 5, 'ratings' => [$this->s2->id]])->assertSessionHasErrors('type');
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

            $this->assertSame(['complete_ok', 'exam_ready', 'loa', 'no_show', 'not_responding', 'other'], collect(VatssaRequest::raisableTypes($training, $mentor))->sort()->values()->all(), "type $type: no solo, and the mentor records Ready to complete");
            $this->actingAs($mentor)->post(route('vatssa.training.request', $training->id), ['type' => 'solo', 'message' => 'Please'])->assertForbidden();
            $this->actingAs($admin)->get(route('training.show', $training->id))->assertOk()
                ->assertSee('Arrange a checkout')->assertSee('Ready for checkout') // Complete appears only after the mentor's Ready to complete
                ->assertDontSee('Mark ready for exam')->assertDontSee('Grant solo endorsement');
            $this->actingAs($training->user->fresh())->get(route('training.show', $training->id))->assertOk()->assertDontSee(VatssaRequest::MENTOR_ASKS);
            $this->followingRedirects()->get(route('vatssa.my-training'))->assertOk()->assertDontSee(VatssaRequest::MENTOR_ASKS)
                ->assertDontSee('>Exam</li>', false)->assertDontSee('>Checkout</li>', false);

            // A checkout can still be arranged and recorded. It upgrades nothing, and failing it does not decide for the mentor.
            DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::AWAITING_EXAM->value]);
            $this->followingRedirects()->get(route('vatssa.my-training'))->assertOk()->assertSee('Next: your checkout.')->assertSee('>Checkout</li>', false);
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
            // Directly, with no checkout and no request needed (Daniël, 4 Dec).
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
            $this->actingAs($training->user->fresh())->followingRedirects()->get(route('vatssa.my-training'))->assertOk()->assertSee('Next: your exam.');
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

        $this->artisan('vatssa:theory-backfill --dry-run --skip-moodle')->assertSuccessful();
        $this->assertSame(0, VatssaTrainingMeta::count(), 'The dry run changes nothing.');
        $this->assertSame(1, $noTheoryMentor->mentors()->count());

        $this->artisan('vatssa:theory-backfill --skip-moodle')->assertSuccessful();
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
        $this->artisan('vatssa:theory-backfill --skip-moodle')->assertFailed();
        $this->artisan('vatssa:theory-backfill --dry-run --skip-moodle')->assertSuccessful();
    }

    #[Test]
    public function the_backfill_reads_the_real_pass_date_from_moodle_and_never_dates_a_tick(): void
    {
        config(['vatssa.theory_stage' => false]);
        $passedAt = now()->subDays(25)->startOfMinute();
        Http::fake(['moodle.test/*' => fn (HttpRequest $request) => match ($request['wsfunction']) {
            'core_user_get_users_by_field' => Http::response([['id' => 5, 'username' => (string) $request['values'][0]]]),
            'local_vatssa_get_exam_attempts' => Http::response(['attempts_allowed' => 3, 'attempts_used' => 1, 'attempts' => [[
                'attempt_id' => 777, 'attempt_number' => 1, 'score_percent' => 88, 'passed' => true, 'finished_at' => $passedAt->toIso8601String()]]]),
            default => Http::response(null),
        }]);
        $passed = $this->training(TrainingStatus::PRE_TRAINING, null, ['created_at' => now()->subDays(60), 'theory_completed' => true]);
        $ticked = $this->training(TrainingStatus::PRE_TRAINING, null, ['created_at' => now()->subDays(50), 'theory_completed' => true]);
        VatssaTrainingMeta::query()->delete();
        // Only the first student has the pass in Moodle.
        Http::fake(['moodle.test/*' => function (HttpRequest $request) use ($passed, $passedAt) {
            $mine = (string) ($request['values'][0] ?? '') === (string) $passed->user_id;

            return match ($request['wsfunction']) {
                'core_user_get_users_by_field' => Http::response($mine || $request['field'] !== 'username' ? [['id' => 5, 'username' => (string) $passed->user_id]] : []),
                'local_vatssa_get_exam_attempts' => Http::response(['attempts_allowed' => 3, 'attempts_used' => 1, 'attempts' => [[
                    'attempt_id' => 777, 'attempt_number' => 1, 'score_percent' => 88, 'passed' => true, 'finished_at' => $passedAt->toIso8601String()]]]),
                default => Http::response(null),
            };
        }]);

        $this->artisan('vatssa:theory-backfill --dry-run')->assertSuccessful();
        $this->assertSame(0, VatssaTheoryResult::count(), 'The dry run reads Moodle but keeps nothing.');
        $this->assertSame(0, VatssaTrainingMeta::count());

        $this->artisan('vatssa:theory-backfill')->assertSuccessful();
        $meta = VatssaTrainingMeta::find($passed->id);
        $this->assertSame(VatssaTrainingMeta::PASSED, $meta->theory_state);
        $this->assertSame($passedAt->toDateString(), $meta->queue_date->toDateString(), 'The real first pass in Moodle.');
        $this->assertSame($passedAt->toDateString(), $meta->theory_state_at->toDateString());

        // A tick with no pass in Moodle: queue date from the application, no theory date, and a task to check it.
        $tick = VatssaTrainingMeta::find($ticked->id);
        $this->assertSame(VatssaTrainingMeta::OVERRIDDEN, $tick->theory_state);
        $this->assertSame(now()->subDays(50)->toDateString(), $tick->queue_date->toDateString());
        $this->assertNull($tick->theory_state_at);
        $this->assertTrue(VatssaRequest::open()->where('training_id', $ticked->id)->where('message', 'like', 'Migration: the theory was ticked%')->exists());
    }

    #[Test]
    public function the_backfill_raises_a_special_task_for_what_needs_a_person(): void
    {
        config(['vatssa.theory_stage' => false]);
        $one = $this->staff('mentor');
        $two = $this->staff('mentor');
        $paused = $this->training(TrainingStatus::ACTIVE_TRAINING, null, ['paused_at' => now()->subDays(10), 'theory_completed' => true]);
        $paused->mentors()->attach($one->id, ['expire_at' => now()->addYear()]);
        $twoMentors = $this->training(TrainingStatus::ACTIVE_TRAINING, null, ['theory_completed' => true]);
        $twoMentors->mentors()->attach([$one->id => ['expire_at' => now()->addYear()], $two->id => ['expire_at' => now()->addYear()]]);
        $soloBack = $this->training(TrainingStatus::PRE_TRAINING);
        Endorsement::factory()->create(['user_id' => $soloBack->user_id, 'type' => 'SOLO', 'valid_to' => now()->addDays(20), 'revoked' => false, 'expired' => false]);
        VatssaTrainingMeta::query()->delete();

        $this->artisan('vatssa:theory-backfill --skip-moodle')->assertSuccessful();
        $this->artisan('vatssa:theory-backfill --skip-moodle')->assertSuccessful(); // twice: raised once
        $tasks = fn (Training $t) => VatssaRequest::open()->where('training_id', $t->id)->where('type', 'other')->pluck('message');
        $this->assertCount(1, $tasks($paused)->filter(fn ($m) => str_contains($m, 'no end date')), 'Raised once, though the backfill ran twice.');
        $this->assertStringContainsString('2 mentors', $tasks($twoMentors)->implode(' | '));
        $this->assertStringContainsString('active solo endorsement', $tasks($soloBack)->implode(' | '));
        $this->assertTrue(VatssaRequest::find(VatssaRequest::where('training_id', $paused->id)->value('id'))->isSpecial());
    }

    #[Test]
    public function the_backfill_flags_no_theory_discord_and_type_rules_and_moves_old_tasks(): void
    {
        config(['vatssa.theory_stage' => false, 'app.mode' => 'division', 'app.owner_code' => 'SSA']);
        $mentor = $this->staff('mentor');
        // In training with no theory record at all.
        $noTheory = $this->training(TrainingStatus::ACTIVE_TRAINING);
        $noTheory->mentors()->attach($mentor->id, ['expire_at' => now()->addYear()]);
        // Not on the VATSSA Discord (the bot reported recently; no member row for this student).
        VatssaDiscordState::put('presence_at', now()->toIso8601String());
        DB::table('vatssa_discord_members')->insert(['user_id' => $noTheory->user_id, 'discord_id' => '1', 'in_server' => true, 'last_seen_at' => now()]);
        $offDiscord = $this->training(TrainingStatus::PRE_TRAINING, null, ['theory_completed' => true]);
        // A Familiarisation for a VATSSA member breaks the type rules.
        $badType = $this->training(TrainingStatus::PRE_TRAINING, null, ['theory_completed' => true]);
        DB::table('trainings')->where('id', $badType->id)->update(['type' => VatssaTrainingRules::FAMILIARISATION]);
        $badType->user->forceFill(['division' => 'SSA', 'rating' => 4])->save();
        DB::table('vatssa_discord_members')->insert(['user_id' => $badType->user_id, 'discord_id' => '2', 'in_server' => true, 'last_seen_at' => now()]);
        // An open upstream task.
        $old = Task::create(['type' => Custom::class, 'subject_user_id' => $noTheory->user_id, 'subject_training_id' => $noTheory->id,
            'assignee_user_id' => $mentor->id, 'creator_user_id' => $mentor->id, 'message' => 'Check the headset', 'status' => TaskStatus::PENDING->value, 'created_at' => now()->subDays(3)]);
        VatssaTrainingMeta::query()->delete();

        $this->artisan('vatssa:theory-backfill --dry-run --skip-moodle')->assertSuccessful();
        $this->assertSame(0, VatssaRequest::count(), 'The dry run moves nothing.');
        $this->artisan('vatssa:theory-backfill --skip-moodle')->assertSuccessful();

        $tasks = fn (Training $t) => VatssaRequest::open()->where('training_id', $t->id)->pluck('message')->implode(' | ');
        $this->assertStringContainsString('in training with no theory on record', $tasks($noTheory));
        $this->assertSame(VatssaTrainingMeta::OVERRIDDEN, VatssaTrainingMeta::find($noTheory->id)->theory_state);
        $this->assertStringContainsString('not on the VATSSA Discord', $tasks($offDiscord));
        $this->assertStringNotContainsString('not on the VATSSA Discord', $tasks($noTheory));
        $this->assertStringContainsString('does not meet the training type rules (Familiarisation is for controllers from another division)', $tasks($badType));

        // The old task is a request now, as it was; the old one is declined, not completed.
        $moved = VatssaRequest::where('training_id', $noTheory->id)->where('message', 'like', 'Old task (%')->firstOrFail();
        $this->assertStringContainsString('Check the headset', $moved->message);
        $this->assertSame($mentor->id, (int) $moved->created_by);
        $this->assertSame(now()->subDays(3)->toDateString(), $moved->created_at->toDateString());
        $this->assertSame(TaskStatus::DECLINED, $old->fresh()->status);
    }

    #[Test]
    public function the_sync_raises_a_task_for_no_exam_a_failing_sync_and_no_attempts_left(): void
    {
        $noExam = $this->training(TrainingStatus::IN_QUEUE, $this->s3); // no exam linked to S3
        $failing = $this->training(TrainingStatus::IN_QUEUE);
        VatssaTrainingMeta::for($failing)->forceFill(['moodle_sync_state' => 'failed', 'moodle_sync_error' => 'Moodle said no'])->save();
        $out = $this->training(TrainingStatus::IN_QUEUE);
        foreach ([1, 2, 3] as $n) {
            VatssaTheoryResult::create(['user_id' => $out->user_id, 'rating_id' => $this->s2->id, 'passed' => false, 'score_percent' => 40, 'finished_at' => now(), 'source' => 'moodle', 'moodle_attempt_id' => 9000 + $n, 'moodle_quiz_id' => 100, 'attempt_number' => $n]);
        }
        $flow = app(VatssaTheoryFlow::class);
        foreach ([1, 2] as $run) { // twice: raised once
            foreach ([$noExam, $failing, $out] as $t) {
                $flow->flagProblems($t->fresh());
            }
        }
        $task = fn (Training $t) => VatssaRequest::open()->where('training_id', $t->id)->where('type', 'other')->pluck('message');
        $this->assertCount(1, $task($noExam));
        $this->assertStringContainsString('No theory exam is linked', $task($noExam)->first());
        $this->assertCount(1, $task($failing));
        $this->assertStringContainsString('Moodle said no', $task($failing)->first());
        $this->assertCount(1, $task($out));
        $this->assertStringContainsString('All 3 attempts at the S2 theory exam used without a pass', $task($out)->first());
    }

    #[Test]
    public function the_backfill_keeps_an_earlier_row_and_its_overrides(): void
    {
        config(['vatssa.theory_stage' => false]);
        $early = $this->training(TrainingStatus::IN_QUEUE);
        VatssaTrainingMeta::for($early)->forceFill(['discord_override_by' => 1])->save();
        $done = $this->training(TrainingStatus::IN_QUEUE);
        VatssaTrainingMeta::for($done)->forceFill(['theory_state' => VatssaTrainingMeta::NOT_REQUIRED, 'theory_state_reason' => 'ATC instructor', 'queue_date' => now()->subDays(9)])->save();

        $this->artisan('vatssa:theory-backfill --skip-moodle')->assertSuccessful();
        $this->artisan('vatssa:theory-backfill --skip-moodle')->assertSuccessful();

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
    public function the_mentor_records_ready_to_complete_and_staff_complete_on_their_ok(): void
    {
        [$training, $mentor] = $this->active();
        DB::table('trainings')->where('id', $training->id)->update(['type' => VatssaTrainingRules::REFRESH]);
        $training = $training->fresh();

        $this->assertTrue(VatssaTheoryStage::canComplete($training, whole: true), 'No checkout or request needed (4 Dec).');
        $this->actingAs($this->staff('atc-training-manager'))->get(route('training.show', $training->id))->assertOk()
            ->assertSee('No checkout needed: complete it when the mentor says the student is ready.')
            ->assertSee('Rarely needed; it can be completed without one')
            ->assertSee('If the training was successful or is finished, do not close it here: use Complete training.');
        $this->assertContains('complete_ok', VatssaRequest::raisableTypes($training, $mentor));
        $this->assertContains('complete_ok', VatssaRequest::raisableTypes($training, $this->staff('pipeline-coordinator')), 'Staff may record it too (4 Dec).');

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

        $this->actingAs($this->staff('pipeline-coordinator'))->post(route('vatssa.requests.done', $request->id))->assertForbidden(); // special: ATM and admin only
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

        // The mentor hears about the new student too (4 Dec), and renders it with the student's details.
        $toMentor = Notification::sent($mentor, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'mentor_new_student');
        $this->assertCount(1, $toMentor);
        $html = $toMentor->first()->toMail($mentor)->render();
        $this->assertStringContainsString('You are now the mentor for ' . e($training->user->name), $html);
        $this->assertStringContainsString('S2 standard training', $html);
        $this->assertNotContains('mentor_new_student', Notification::sent($training->user, VatssaTemplatedNotification::class)->map(fn ($n) => $n->key)->all());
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
        $this->actingAs($student)->followingRedirects()->get(route('vatssa.my-training'))->assertOk()->assertSee('Your exam was not passed this time.');

        $training->mentors()->detach();
        VatssaTrainingMeta::whereKey($training->id)->update(['mentor_lost_at' => now()]);
        $this->actingAs($student)->followingRedirects()->get(route('vatssa.my-training'))->assertOk()->assertSee('You are on the priority list: number 1 of 1.');

        $refresh = $this->training(TrainingStatus::IN_QUEUE);
        DB::table('trainings')->where('id', $refresh->id)->update(['type' => VatssaTrainingRules::REFRESH]);
        $this->actingAs($refresh->user)->followingRedirects()->get(route('vatssa.my-training'))->assertOk()->assertSee('You can go straight to the');

        $passed = $this->training(TrainingStatus::COMPLETED);
        DB::table('trainings')->where('id', $passed->id)->update(['closed_at' => now()]);
        TrainingExamination::factory()->create(['training_id' => $passed->id, 'result' => 'PASSED', 'examination_date' => now()]);
        $this->actingAs($passed->user)->followingRedirects()->get(route('vatssa.my-training'))->assertOk()
            ->assertSee('Congratulations, you passed.')->assertSee('7 days after this training was completed');
    }

    #[Test]
    public function the_theory_seeder_fills_every_state(): void
    {
        $this->seed(VatssaTheorySeeder::class);

        $this->assertGreaterThan(0, VatssaTrainingMeta::where('theory_state', VatssaTrainingMeta::PASSED)->count());
        $this->assertGreaterThan(0, VatssaTrainingMeta::whereNotNull('mentor_lost_at')->count());
        $this->assertSame(1, VatssaRequest::where('type', 'complete_ok')->count());
    }

    // The UI walk-through, 3 December ----------------------------------------------------------------

    #[Test]
    public function a_student_whose_rating_has_no_exam_is_told_staff_will_contact_them(): void
    {
        $c1 = Rating::factory()->create(['vatsim_rating' => 5, 'name' => 'C1']);
        $noExam = $this->training(TrainingStatus::IN_QUEUE, $c1);
        $this->actingAs($noExam->user)->followingRedirects()->get(route('vatssa.my-training'))->assertOk()->assertSee('Training staff will contact you about your theory.');
    }

    #[Test]
    public function using_every_attempt_is_said_to_the_student_and_to_staff(): void
    {
        $training = $this->training(TrainingStatus::IN_QUEUE);
        foreach ([1, 2, 3] as $n) {
            VatssaTheoryResult::create(['user_id' => $training->user_id, 'rating_id' => $this->s2->id, 'passed' => false, 'score_percent' => 50, 'attempt_number' => $n,
                'finished_at' => now()->subDays(4 - $n), 'source' => 'moodle', 'moodle_attempt_id' => 700 + $n, 'moodle_quiz_id' => 100]);
        }
        $this->actingAs($training->user)->followingRedirects()->get(route('vatssa.my-training'))->assertOk()
            ->assertSee('You have used all your attempts at the theory exam.')->assertSee('Training staff will contact you about what happens next.');
        $this->actingAs($this->staff('atc-training-manager'))->get(route('training.show', $training->id))->assertOk()
            ->assertSee('All attempts used.')->assertSee('Grant extra attempts, or close the training.');
    }

    #[Test]
    public function theory_done_without_an_attempt_does_not_offer_attempts(): void
    {
        $training = $this->waiting();
        $this->actingAs($training->user)->followingRedirects()->get(route('vatssa.my-training'))->assertOk()
            ->assertSee('No attempts on record: the theory already counts as done.')->assertDontSee('No attempts yet. You have 3');
        $this->actingAs($this->staff('atc-training-manager'))->get(route('training.show', $training->id))->assertOk()
            ->assertSee('No attempts on record: the theory already counts as done.');
    }

    #[Test]
    public function the_confirm_box_says_what_happens_to_the_mentor(): void
    {
        [$training] = $this->active();
        TrainingInterest::create(['training_id' => $training->id, 'key' => sha1('w10'), 'deadline' => now()->addDays(10)]);
        $this->actingAs($training->user)->followingRedirects()->get(route('vatssa.my-training'))->assertOk()
            ->assertSee('your mentor is freed for another student')->assertDontSee('you lose your place');
    }

    #[Test]
    public function the_move_dialog_shows_who_is_already_behind(): void
    {
        $first = $this->waiting(40);
        $this->waiting(30);
        $this->actingAs($this->staff('atc-training-manager'))->get(route('training.show', $first->id))->assertOk()
            ->assertSee('already behind ' . $first->user->first_name);
    }

    #[Test]
    public function fss_calls_its_last_session_an_operational_training_session(): void
    {
        $fss = Rating::factory()->create(['vatsim_rating' => null, 'name' => 'FSS']);
        [$training] = $this->active();
        $training->ratings()->sync([$fss->id]);
        $this->actingAs($this->staff('atc-training-manager'))->get(route('training.show', $training->id))->assertOk()
            ->assertSee('Arrange an Operational Training Session')->assertDontSee('Arrange a checkout');
    }

    #[Test]
    public function a_paused_training_offers_no_solo_and_no_exam(): void
    {
        [$training, $mentor] = $this->active();
        DB::table('trainings')->where('id', $training->id)->update(['paused_at' => now()]);
        VatssaTrainingMeta::whereKey($training->id)->update(['paused_until' => now()->addDays(10)->toDateString()]);
        $training = $training->fresh();

        $this->assertFalse(VatssaTrainingRules::soloAllowed($training));
        $this->assertNotContains('solo', VatssaRequest::raisableTypes($training, $mentor));
        $this->assertNotContains('exam_ready', VatssaRequest::raisableTypes($training, $mentor));
        $this->assertNotContains(TrainingStatus::AWAITING_EXAM, VatssaTheoryStage::allowedTargets($training));
        $this->actingAs($this->staff('atc-training-manager'))->get(route('training.show', $training->id))->assertOk()
            ->assertDontSee('Grant solo endorsement')->assertDontSee('Mark ready for exam');
    }

    #[Test]
    public function the_leave_request_and_reopen_dialogs_say_what_happens(): void
    {
        [$training, $mentor] = $this->active();
        $leave = VatssaRequest::raise($training, 'loa', 'Away', $mentor, ['until' => now()->addDays(9)->toDateString()]);
        $this->assertStringContainsString('Any solo endorsement the student holds ends.', $leave->doneText());

        $closed = $this->waiting();
        DB::table('trainings')->where('id', $closed->id)->update(['status' => TrainingStatus::CLOSED_BY_STAFF->value]);
        $texts = collect(VatssaTheoryStage::statusActions($closed->fresh()))->pluck('text')->implode(' ');
        $this->assertStringContainsString('The student is emailed that it was reopened and that they are on the waiting list.', $texts);
    }

    #[Test]
    public function the_theory_exams_page_names_each_quiz_by_its_own_id_and_hides_archived_courses(): void
    {
        // Two courses, so a renumbered list would put the second course's quiz name on the wrong row (17 Dec).
        Http::fake(['moodle.test/*' => function (HttpRequest $request) {
            return match ($request['wsfunction']) {
                'core_course_get_courses' => Http::response([
                    ['id' => 1, 'fullname' => 'Site'], ['id' => 10, 'fullname' => 'S2 Training'],
                    ['id' => 11, 'fullname' => 'S3 Training'], ['id' => 12, 'fullname' => '[ARCHIVED] S2 Theory Exam'],
                ]),
                'mod_quiz_get_quizzes_by_courses' => Http::response(['quizzes' => [
                    ['id' => 5, 'course' => 11, 'coursemodule' => 50, 'name' => 'Approach Quiz'],
                    ['id' => 100, 'course' => 10, 'coursemodule' => 404, 'name' => 'S2 Theory Exam'],
                    ['id' => 7, 'course' => 12, 'coursemodule' => 70, 'name' => 'Old S2 Exam'],
                ]]),
                default => Http::response([]),
            };
        }]);

        $html = $this->actingAs($this->staff('admin'))->get(route('vatssa.admin.theory-exams'))->assertOk()->getContent();
        $row = substr($html, strpos($html, '<tbody>'), strpos($html, '</tbody>') - strpos($html, '<tbody>'));
        $this->assertStringContainsString('S2 Theory Exam', $row, 'Quiz 100 shows its own name in the table.');
        $this->assertStringNotContainsString('Approach Quiz', $row);
        $this->assertStringContainsString('S3 Training (id 11)', $html);
        $this->assertStringNotContainsString('[ARCHIVED] S2 Theory Exam (id 12)', $html, 'Archived courses are not offered.');
        $this->assertStringNotContainsString('id="vtLower12"', $html);
    }

    #[Test]
    public function with_the_stage_on_the_statuses_are_named_by_their_stage(): void
    {
        $this->assertSame('Theory stage', TrainingStatus::IN_QUEUE->label());
        $this->assertSame('Waiting for a mentor', TrainingStatus::PRE_TRAINING->label());
        config(['vatssa.theory_stage' => false]);
        $this->assertSame('In queue', TrainingStatus::IN_QUEUE->label());
        $this->assertSame('Pre-training', TrainingStatus::PRE_TRAINING->label());
    }

    #[Test]
    public function the_admin_pages_show_the_approved_texts_and_the_preview_rule(): void
    {
        $admin = $this->staff('admin');
        $this->actingAs($admin)->get(route('vatssa.admin.templates'))->assertOk()->assertSee('Default')->assertDontSee('Approved')->assertDontSee('>Draft<', false);
        $this->actingAs($admin)->get(route('vatssa.admin.theory-exams'))->assertOk()->assertSee('No previews:');
    }

    #[Test]
    public function a_reopened_training_goes_to_the_back_of_the_waiting_list(): void
    {
        $training = $this->waiting(60);
        VatssaTrainingMeta::whereKey($training->id)->update(['mentor_lost_at' => now()->subDays(50), 'priority_reason' => 'Had a mentor before']);
        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::CLOSED_BY_STUDENT->value, 'closed_at' => now()->subDays(5)]);
        $behind = $this->waiting(10);

        $training->fresh()->update(['status' => TrainingStatus::PRE_TRAINING->value]);

        $meta = VatssaTrainingMeta::find($training->id);
        $this->assertTrue($meta->queue_date->isToday());
        $this->assertNull($meta->mentor_lost_at, 'Not back on the priority list.');
        $this->assertSame([$behind->id, $training->id], VatssaPipelines::waitingList('S2')->pluck('id')->all());
        $this->assertSame(1, VatssaQueueDateChange::where('training_id', $training->id)->count(), 'The old date is kept in the history.');
    }

    #[Test]
    public function the_priority_list_text_gives_the_real_place(): void
    {
        $first = $this->waiting(60);
        $second = $this->waiting(50);
        VatssaTrainingMeta::whereKey($first->id)->update(['mentor_lost_at' => now()->subDays(9)]);
        VatssaTrainingMeta::whereKey($second->id)->update(['mentor_lost_at' => now()->subDays(3)]);

        $this->assertSame([2, 2], VatssaPipelines::priorityPosition($second->fresh()));
        $this->actingAs($second->user)->followingRedirects()->get(route('vatssa.my-training'))->assertOk()
            ->assertSee('You are on the priority list: number 2 of 2.')->assertDontSee('next free');
    }

    #[Test]
    public function using_every_attempt_raises_a_task_and_a_discord_alert_once(): void
    {
        $training = $this->training(TrainingStatus::IN_QUEUE);
        $flow = app(VatssaTheoryFlow::class);
        foreach ([1, 2, 3] as $n) {
            $flow->recordAttempt($training->user_id, 100, ['attempt_id' => 800 + $n, 'attempt_number' => $n, 'score_percent' => 50, 'passed' => false, 'finished_at' => now()->subDays(4 - $n)->toIso8601String()]);
        }
        $flow->recordAttempt($training->user_id, 100, ['attempt_id' => 803, 'attempt_number' => 3, 'score_percent' => 52, 'passed' => false, 'finished_at' => now()->toIso8601String()]);

        $tasks = VatssaRequest::where('training_id', $training->id)->where('type', 'other')->get();
        $this->assertCount(1, $tasks);
        $this->assertStringContainsString('All 3 attempts at the S2 theory exam used without a pass', $tasks->first()->message);
        $this->assertSame(1, VatssaStaffAlert::where('kind', 'attempts_used')->count());
    }

    #[Test]
    public function the_pipeline_overview_counts_every_stage_for_staff_only(): void
    {
        $this->training(TrainingStatus::IN_QUEUE);
        $this->waiting(30);
        $priority = $this->waiting(20);
        VatssaTrainingMeta::whereKey($priority->id)->update(['mentor_lost_at' => now()->subDay()]);
        [$active] = $this->active();

        $this->actingAs($active->user)->get(route('vatssa.stats.pipeline'))->assertForbidden();
        $this->actingAs($this->staff('atc-training-manager'))->get(route('vatssa.stats.pipeline'))->assertRedirect(route('vatssa.stats.theory'));
        $this->get(route('vatssa.stats.theory'))->assertOk()
            ->assertSee('Theory stage')->assertSee('Waiting for a mentor')->assertSee('Priority list')->assertSee('Where we need you');
    }

    #[Test]
    public function the_member_page_has_the_training_pages_header_and_tabs(): void
    {
        [$training] = $this->active();
        $this->actingAs($this->staff('admin'))->get(route('user.show', $training->user_id))->assertOk()
            ->assertSee('id="vtMemberTabs"', false)->assertSee('data-vt-tab="Trainings"', false)->assertSee('data-vt-tab="Theory"', false)
            ->assertSee('Last signed in to CC')->assertSee('fa-tower-broadcast', false)->assertSee('id="vtRatingHours"', false)->assertSee('data-vt-tab="Terminal log"', false)
            ->assertSee('data-vt-tab="Groups"', false)->assertSee('data-vt-tab="Feedback"', false)->assertSee('data-vt-addrole', false)->assertDontSee('data-vt-tab="Activity"', false)->assertSee($training->user->email);
        // Add to a group: offered for the groups the viewer manages and the member is not in yet.
        $group = VatssaGroup::create(['name' => 'Event team', 'created_by' => 1]);
        $this->get(route('user.show', $training->user_id))->assertSee('id="vtAddToGroup"', false)
            ->assertSee(route('vatssa.groups.members.add', $group), false);
        VatssaGroupMember::create(['group_id' => $group->id, 'user_id' => $training->user_id, 'added_by' => 1]);
        $this->get(route('user.show', $training->user_id))->assertDontSee('id="vtAddToGroup"', false)->assertSee('Event team');
        config(['vatssa.theory_stage' => false]);
        $this->get(route('user.show', $training->user_id))->assertOk()->assertDontSee('id="vtMemberTabs"', false);
    }

    #[Test]
    public function student_and_mentor_see_how_to_reach_each_other(): void
    {
        [$training, $mentor] = $this->active();
        DB::table('vatssa_discord_members')->insert(['discord_id' => '111', 'user_id' => $mentor->id, 'name' => 'mentor_on_discord', 'in_server' => true, 'last_seen_at' => now()]);

        $this->actingAs($training->user)->get(route('training.show', $training->id))->assertOk()
            ->assertSee('How to contact your mentor')->assertSee($mentor->email)->assertSee('mentor_on_discord')
            ->assertSee('Your mentor sees the same details about you.');
        $this->actingAs($mentor)->get(route('training.show', $training->id))->assertOk()
            ->assertSee('How to contact your student')->assertSee($training->user->email);

        $waiting = $this->waiting();
        $this->actingAs($waiting->user)->get(route('training.show', $waiting->id))->assertOk()->assertDontSee('How to contact');
    }

    #[Test]
    public function update_now_asks_every_source_once_a_minute(): void
    {
        [$training] = $this->active();
        $admin = $this->staff('admin');
        Http::fake();

        $this->actingAs($training->user)->post(route('vatssa.user.refresh', $training->user_id))->assertForbidden();
        $this->actingAs($admin)->from(route('user.show', $training->user_id))->post(route('vatssa.user.refresh', $training->user_id))
            ->assertRedirect(route('user.show', $training->user_id))->assertSessionHas('success');
        $this->assertTrue((bool) DB::table('vatssa_vatsim_members')->where('cid', $training->user_id)->value('needs_lookup'), 'VATSIM looks the member up again.');
        $this->assertTrue(DB::table('vatssa_discord_queue')->where('user_id', $training->user_id)->exists(), 'The bot syncs their roles.');
        $this->post(route('vatssa.user.refresh', $training->user_id))->assertSessionHasErrors();
    }

    #[Test]
    public function the_report_counts_long_waits_and_has_no_closure_tables(): void
    {
        $this->waiting(100);
        $this->waiting(70);
        $this->waiting(10);
        $paused = $this->waiting(5);
        VatssaTrainingMeta::whereKey($paused->id)->update(['paused_until' => now()->addWeek()]);
        DB::table('trainings')->where('id', $paused->id)->update(['paused_at' => now()]);

        $page = $this->actingAs($this->staff('atc-training-manager'))->get(route('vatssa.stats.theory'))->assertOk();
        $all = collect($page->viewData('rows'))->firstWhere('pipeline', 'All');
        $this->assertSame(2, $all['over_2_months']);
        $this->assertSame(1, $all['over_3_months']);
        $this->assertSame(1, $page->viewData('pipeline')['total']['paused']);
        $page->assertSee('Pass on first try')->assertSee('Average days to pass')->assertSee('CPT pass on first try')
            ->assertDontSee('Closures in the period')->assertDontSee('Quarter report')->assertDontSee('Every open training today');
    }

    #[Test]
    public function special_requests_are_for_the_atm_and_admins_only(): void
    {
        [$training, $mentor] = $this->active();
        VatssaRequest::raise($training, 'other', 'Check their availability', $mentor);

        $this->actingAs($training->user)->get(route('vatssa.requests.index'))->assertForbidden();
        // ATM and admin only (Daniël, 4 Dec).
        $pc = $this->staff('pipeline-coordinator');
        $this->actingAs($pc)->get(route('vatssa.requests.index'))->assertForbidden();
        $this->actingAs($pc)->get('/trainings')->assertOk()->assertDontSee('id="vtSpecialCount"', false);
        $this->actingAs($this->staff('atc-training-manager'))->get(route('vatssa.requests.index'))->assertOk()
            ->assertSee('Special tasks')->assertSee('Check their availability')->assertSee('Handle');
        $this->actingAs($this->staff('admin'))->get(route('vatssa.requests.index'))->assertOk();

        // Handling: a coordinator still handles the routine requests, never a special one.
        $task = VatssaRequest::where('type', 'other')->firstOrFail();
        $this->actingAs($pc)->post(route('vatssa.requests.done', $task->id))->assertForbidden();
        $this->actingAs($pc)->post(route('vatssa.requests.decline', $task->id), ['note' => 'No'])->assertForbidden();
        $this->assertSame(VatssaRequest::OPEN, $task->fresh()->status);
        $this->actingAs($pc)->get(route('training.show', $training->id))->assertOk()->assertSee('ATM or admin');
        $leave = VatssaRequest::raise($training, 'loa', 'Away', $mentor, ['until' => now()->addDays(9)->toDateString()]);
        $this->actingAs($pc)->post(route('vatssa.requests.decline', $leave->id), ['note' => 'Not now'])->assertSessionHasNoErrors();
        $this->assertSame(VatssaRequest::DECLINED, $leave->fresh()->status);
        $this->actingAs($this->staff('atc-training-manager'))->post(route('vatssa.requests.done', $task->id))->assertSessionHasNoErrors();
        $this->assertSame(VatssaRequest::DONE, $task->fresh()->status);
    }

    #[Test]
    public function only_special_requests_go_to_the_special_page_and_show_green(): void
    {
        [$training, $mentor] = $this->active();
        $exam = VatssaRequest::raise($training, 'exam_ready', 'Ready now', $mentor);
        $leave = VatssaRequest::raise($training, 'loa', 'Away', $mentor, ['until' => now()->addDays(9)->toDateString()]);
        $task = VatssaRequest::raise($training, 'other', 'Grant two extra attempts', $mentor);
        $upgrade = VatssaRequest::raise($training, 'rating_upgrade', 'Upgrade to S2', null);
        $closed = $this->waiting();
        DB::table('trainings')->where('id', $closed->id)->update(['status' => TrainingStatus::CLOSED_BY_STAFF->value]);
        $offList = VatssaRequest::raise($closed->fresh(), 'close', 'Left VATSIM', null);

        $this->assertFalse($exam->isSpecial());
        $this->assertFalse($leave->isSpecial());
        $this->assertTrue($task->isSpecial());
        $this->assertTrue($upgrade->isSpecial());
        $this->assertTrue($offList->isSpecial(), 'a request on a training Open requests does not list');

        $atm = $this->staff('atc-training-manager');
        $page = $this->actingAs($atm)->get(route('vatssa.requests.index'))->assertOk()
            ->assertSee('Grant two extra attempts')->assertSee('Upgrade to S2')->assertSee('Left VATSIM')->assertDontSee('Ready now')->assertDontSee('>Away<', false);
        $this->assertStringContainsString('vt-action special', $page->getContent());

        // On Open requests: the routine requests stay purple, the special ones are green, and the sections fold.
        $open = $this->actingAs($atm)->get('/trainings')->assertOk()->getContent();
        $this->assertStringContainsString('vt-action special', $open);
        $this->assertMatchesRegularExpression('/class="vt-action\s*"[^>]*title="Ready now"/', $open);
        $this->assertStringContainsString('vt-collapsible', $open);
        $this->assertStringContainsString('id="vtSpecialCount">3<', $open);
        // The Type column leads with the type; the rating the Pipeline column already names is not repeated.
        $this->assertStringContainsString('<th>Type</th>', $open);
        $this->assertStringNotContainsString('<th>Training</th>', $open);
    }

    #[Test]
    public function the_training_page_head_lists_the_details_with_their_dates(): void
    {
        $waiting = $this->waiting(12);
        $atm = $this->staff('atc-training-manager');
        $this->actingAs($atm)->get(route('training.show', $waiting->id))->assertOk()
            ->assertSee('Training details')->assertSee('Applied')->assertSee('Waiting list (S2)')
            ->assertSee('On the waiting list since')->assertSee(now()->subDays(12)->toEuropeanDate())
            ->assertSee('<dt>Waited for a mentor</dt><dd>12 days</dd>', false)->assertDontSee('<dt>Mentor</dt>', false)->assertDontSee('Training started');

        [$active] = $this->active();
        DB::table('trainings')->where('id', $active->id)->update(['started_at' => now()->subDays(3)]);
        $this->actingAs($atm)->get(route('training.show', $active->id))->assertOk()
            ->assertSee('Training started')->assertSee(now()->subDays(3)->toEuropeanDate())->assertSee('Queue date');
    }

    #[Test]
    public function mentors_and_the_student_get_the_details_header_without_staff_parts(): void
    {
        $priority = $this->waiting(20);
        VatssaTrainingMeta::whereKey($priority->id)->update(['mentor_lost_at' => now()->subDays(2), 'priority_reason' => 'INTERNAL NOTE']);
        $this->actingAs($priority->user)->get(route('training.show', $priority->id))->assertOk()
            ->assertSee('Training details')->assertSee('Priority list')->assertDontSee('INTERNAL NOTE')->assertDontSee('Needs one')
            ->assertDontSee('<i class="fas fa-hand"></i> Action needed', false)->assertDontSee('data-bs-target="#vtDiscord"', false)->assertDontSee("'s training for", false);
        $this->actingAs($this->staff('atc-training-manager'))->get(route('training.show', $priority->id))->assertSee('INTERNAL NOTE');

        [$active, $mentor] = $this->active();
        $this->actingAs($mentor)->get(route('training.show', $active->id))->assertOk()
            ->assertSee('Training details')->assertSee($mentor->name)->assertDontSee('data-bs-target="#vtDiscord"', false);
    }

    #[Test]
    public function an_active_training_shows_grant_solo_next_to_mark_ready_for_exam(): void
    {
        [$active] = $this->active();
        $page = $this->actingAs($this->staff('atc-training-manager'))->get(route('training.show', $active->id))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/class="vt-next".*?Mark ready for exam.*?class="btn btn-outline-success"><i class="fas fa-clock"><\/i> Grant solo endorsement/s', $page);
    }

    #[Test]
    public function both_finish_requests_say_the_checkout_is_not_needed(): void
    {
        [$training, $mentor] = $this->active();
        DB::table('trainings')->where('id', $training->id)->update(['type' => VatssaTrainingRules::REFRESH]);
        $first = $training->user->first_name;

        $this->actingAs($mentor)->get(route('training.show', $training->id))->assertOk()
            ->assertSee('A checkout is not needed. If you feel ' . $first . ' needs one, close this and use Request, Ready for checkout instead.')
            ->assertSee('A checkout is not needed for this training. Ask for one only if you feel ' . $first . ' needs it.')
            ->assertDontSee('please tick here');
    }

    #[Test]
    public function the_mentor_logs_a_no_show_and_asks_for_an_activity_check(): void
    {
        [$training, $mentor] = $this->active();
        $this->assertContains('no_show', VatssaRequest::raisableTypes($training, $mentor));
        $this->assertContains('not_responding', VatssaRequest::raisableTypes($training, $mentor));
        $this->assertNotContains('no_show', VatssaRequest::raisableTypes($training, $training->user), 'The student does not log their own no-show.');

        // Several no-shows may be open at once.
        $this->actingAs($mentor)->post(route('vatssa.training.request', $training->id), ['type' => 'no_show', 'message' => 'Tuesday 18:00, no word'])->assertSessionHasNoErrors();
        $this->actingAs($mentor)->post(route('vatssa.training.request', $training->id), ['type' => 'no_show', 'message' => 'Thursday 18:00 too'])->assertSessionHasNoErrors();
        $this->assertSame(2, VatssaRequest::where('type', 'no_show')->count());

        $this->actingAs($mentor)->post(route('vatssa.training.request', $training->id), ['type' => 'not_responding', 'message' => 'Three DMs, no answer'])->assertSessionHasNoErrors();
        $ask = VatssaRequest::where('type', 'not_responding')->firstOrFail();
        Notification::fake();
        $this->actingAs($this->staff('atc-training-manager'))->post(route('vatssa.requests.done', $ask->id))->assertSessionHasNoErrors();
        $this->assertSame(VatssaRequest::DONE, $ask->fresh()->status);
        $this->assertTrue(TrainingInterest::where('training_id', $training->id)->whereNull('confirmed_at')->exists(), 'Accepting it sends the activity check.');
    }

    #[Test]
    public function the_training_page_is_one_tabbed_box_with_shortcuts_for_everyone(): void
    {
        [$training, $mentor] = $this->active();
        $page = $this->actingAs($mentor)->get(route('training.show', $training->id))->assertOk()->getContent();
        // One box with a tab per section (4 Dec): reports first, then the timeline, then the rest.
        $this->assertStringContainsString('id="vtTabBox"', $page);
        foreach (['data-vt-tab="Training reports" data-vt-order="1"', 'data-vt-tab="Timeline" data-vt-order="2"', 'data-vt-tab="Theory" data-vt-order="3"', 'data-vt-tab="Application" data-vt-order="8"'] as $tab) {
            $this->assertStringContainsString($tab, $page);
        }
        $this->assertStringNotContainsString('data-vt-tab="Interest confirmations"', $page, 'Mentors: only while a check waits for an answer.');
        // Header: CID, Training ("S2 Standard"), Email, Discord, the mentor last as a link; details always folded.
        $this->assertMatchesRegularExpression('/class="vt-key".*?<dt>CID<\/dt>.*?<dt>Training<\/dt><dd>S2 Standard.*?<dt>Email<\/dt>.*?<dt>Discord<\/dt>.*?<dt>Mentor<\/dt><dd><a href="[^"]*\/user\/' . $mentor->id . '"/s', $page);
        $this->assertStringContainsString('<details class="vt-details">', $page);
        $this->assertStringContainsString('fa-hand"></i><span class="vt-lbl-actions"> Mentor actions</span></button>', $page);
        // Shortcuts for the mentor: Add comment and Create training report.
        $this->assertStringContainsString('data-vt-comment', $page);
        $this->assertMatchesRegularExpression('/vt-headbtns.*?data-vt-comment.*?fa-plus"><\/i><span class="vt-lbl-create"> Create<\/span><\/button>.*?href="' . preg_quote(route('training.report.create', ['training' => $training->id]), '/') . '"/s', $page);
        $student = $this->actingAs($training->user)->get(route('training.show', $training->id))->getContent();
        $this->assertStringContainsString('fa-hand"></i><span class="vt-lbl-actions"> Student actions</span></button>', $student);
        // The student cannot open the mentor's profile, so the mentor's name is not a link for them (4 Dec).
        $this->assertMatchesRegularExpression('/<dt>Mentor<\/dt><dd>' . preg_quote(e($mentor->name), '/') . '<\/dd>/', $student);

        // Staff: the same box, plus the Actions card with Add comment and the Edit icon last.
        $staff = $this->actingAs($this->staff('atc-training-manager'))->get(route('training.show', $training->id))->getContent();
        $this->assertStringContainsString('data-vt-tab="Interest confirmations"', $staff);
        $this->assertStringContainsString('<div class="card shadow mb-4 vt-actions">', $staff);
        $this->assertMatchesRegularExpression('/vt-actions.*?data-vt-comment.*?More actions.*?aria-label="Edit training"/s', $staff, 'Staff: Add comment in the Actions card.');
        $this->assertStringContainsString('<details class="vt-details">', $staff, 'Folded for staff too.');
    }

    #[Test]
    public function the_priority_list_can_go_back_to_the_theory_stage(): void
    {
        // Lost a mentor in Active training, theory overridden: back to the Theory stage, off the priority list (4 Dec).
        [$training, $mentor] = $this->active();
        $atm = $this->staff('atc-training-manager');
        app(VatssaTheory::class)->setManual($training, VatssaTrainingMeta::OVERRIDDEN, 'permanent', 'Old member', $atm);
        $training->mentors()->detach();
        VatssaTrainingMeta::whereKey($training->id)->update(['mentor_lost_at' => now()->subDay()]);
        $training = $training->fresh();
        $this->assertTrue(VatssaPipelines::isPriority($training));
        $this->actingAs($atm)->get(route('training.show', $training->id))->assertOk()->assertSee('Back to the Theory stage');

        $this->actingAs($atm)->post(route('vatssa.training.theory', $training->id), ['state' => 'clear'])->assertSessionHasNoErrors();
        $fresh = $training->fresh();
        $meta = VatssaTrainingMeta::peek($fresh);
        $this->assertSame(TrainingStatus::IN_QUEUE, $fresh->status);
        $this->assertSame(VatssaTrainingMeta::NOT_PASSED, $meta->theory_state);
        $this->assertNull($meta->mentor_lost_at, 'Off the priority list.');
        Notification::assertNotSentTo($fresh->user, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'theory_reopened'); // automation off: no email

        // With a mentor: never.
        [$withMentor] = $this->active();
        app(VatssaTheory::class)->setManual($withMentor, VatssaTrainingMeta::OVERRIDDEN, 'permanent', 'Old member', $atm);
        $this->actingAs($atm)->post(route('vatssa.training.theory', $withMentor->id), ['state' => 'clear'])->assertSessionHasErrors();
        $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $withMentor->fresh()->status);
    }

    #[Test]
    public function the_student_is_emailed_when_an_override_undone_sends_them_back_to_theory(): void
    {
        config(['vatssa.theory_automation' => true]);
        $atm = $this->staff('atc-training-manager');
        $training = $this->waiting();
        app(VatssaTheory::class)->setManual($training, VatssaTrainingMeta::OVERRIDDEN, 'permanent', 'Known controller', $atm);
        $this->actingAs($atm)->post(route('vatssa.training.theory', $training->id), ['state' => 'clear'])->assertSessionHasNoErrors();

        $this->assertSame(TrainingStatus::IN_QUEUE, $training->fresh()->status);
        $sent = Notification::sent($training->user, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'theory_reopened');
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('no longer marked as complete', $sent->first()->toMail($training->user)->render());
    }

    #[Test]
    public function the_discord_waiver_and_extra_attempts_can_be_undone(): void
    {
        $atm = $this->staff('atc-training-manager');
        $training = $this->waiting();
        // Waiving it is in More actions, not in the header (4 Dec).
        $this->actingAs($atm)->get(route('training.show', $training->id))->assertSee('Waive Discord requirement')->assertDontSee('>Waive</button>', false);
        $this->actingAs($atm)->post(route('vatssa.training.requirement', $training->id), ['what' => 'discord', 'reason' => 'Lives offline'])->assertSessionHasNoErrors();
        $this->assertNotNull(VatssaTrainingMeta::peek($training->fresh())->discord_override_by);
        $this->actingAs($atm)->get(route('training.show', $training->id))->assertSee('Remove Discord waiver');
        $this->assertStringNotContainsString('data-bs-target="#vtDiscord"', $this->actingAs($atm)->get(route('training.show', $training->id))->getContent(), 'Once waived, only the undo is offered.');
        $this->actingAs($atm)->post(route('vatssa.training.requirement', [$training->id, 'what' => 'discord', 'undo' => 1]))->assertSessionHasNoErrors();
        $this->assertNull(VatssaTrainingMeta::peek($training->fresh())->discord_override_by);

        // Extra attempts: Moodle's limit goes back down, never below what is used.
        $theory = $this->training(TrainingStatus::IN_QUEUE);
        VatssaTrainingMeta::for($theory)->forceFill(['attempts_granted' => 2])->save();
        $set = [];
        Http::fake(['moodle.test/*' => function (HttpRequest $request) use (&$set) {
            if ($request['wsfunction'] === 'local_vatssa_set_user_attempts') {
                $set[] = (int) $request['attempts'];
            }

            return match ($request['wsfunction']) {
                'core_user_get_users_by_field' => Http::response([['id' => 5, 'username' => (string) $request['values'][0] ?? 'x']]),
                'local_vatssa_get_exam_attempts' => Http::response(['attempts' => [], 'attempts_allowed' => 5, 'attempts_used' => 4]),
                default => Http::response(null),
            };
        }]);
        $this->actingAs($atm)->get(route('training.show', $theory->id))->assertSee('Take back extra attempts');
        $this->actingAs($atm)->post(route('vatssa.training.attempts.revoke', $theory->id))->assertSessionHasNoErrors();
        $this->assertSame([4], $set, '5 allowed minus 2 granted is 3, but 4 are used: 4.');
        $this->assertSame(0, (int) VatssaTrainingMeta::peek($theory->fresh())->attempts_granted);
    }

    #[Test]
    public function the_steps_show_waiting_for_a_mentor_on_the_priority_list(): void
    {
        [$training] = $this->active();
        $training->mentors()->detach();
        VatssaTrainingMeta::whereKey($training->id)->update(['mentor_lost_at' => now()->subDay()]);
        $page = $this->actingAs($training->user)->get(route('training.show', $training->id))->assertOk()->getContent();
        // The current step is Waiting for a mentor, not Training (4 Dec).
        $this->assertStringContainsString('<li class="current">Waiting for a mentor (priority list)</li>', $page);
        $this->assertStringContainsString('<li class="">Training</li>', $page);
    }

    #[Test]
    public function every_exam_result_raises_a_task(): void
    {
        $atm = $this->staff('atc-training-manager');
        $pc = $this->staff('pipeline-coordinator');
        $position = Position::factory()->create()->id;
        $exam = function (string $result) use ($atm, $position) {
            [$training] = $this->active();
            DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::AWAITING_EXAM->value]);
            $this->actingAs($atm);
            TrainingExamination::create(['training_id' => $training->id, 'examiner_id' => $atm->id, 'examination_date' => now()->format('Y-m-d'), 'position_id' => $position, 'result' => $result]);

            return $training->fresh();
        };

        $failed = $exam('FAILED');
        $task = VatssaRequest::where('training_id', $failed->id)->where('type', 'exam_result')->firstOrFail();
        $this->assertFalse($task->isSpecial(), 'Routine: the coordinators handle it.');
        $this->actingAs($pc)->post(route('vatssa.requests.done', $task->id))->assertSessionHasNoErrors();
        $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $failed->fresh()->status, 'Failed: back to Active training.');

        foreach (['INCOMPLETE' => 'was not completed', 'POSTPONED' => 'was postponed'] as $result => $text) {
            $training = $exam($result);
            $task = VatssaRequest::where('training_id', $training->id)->where('type', 'exam_result')->firstOrFail();
            $this->assertStringContainsString($text, $task->message);
            $this->actingAs($pc)->post(route('vatssa.requests.done', $task->id))->assertSessionHasNoErrors();
            $this->assertSame(TrainingStatus::AWAITING_EXAM, $training->fresh()->status, $result . ': stays in Awaiting exam.');
        }

        $passed = $exam('PASSED');
        $this->assertEqualsCanonicalizing(['complete_ok', 'rating_upgrade'], VatssaRequest::where('training_id', $passed->id)->pluck('type')->all());
    }

    #[Test]
    public function the_ready_for_exam_request_is_handled_with_a_mark_ready_button(): void
    {
        [$training, $mentor] = $this->active();
        VatssaRequest::raise($training, 'exam_ready', 'Ready now', $mentor);

        $this->actingAs($this->staff('atc-training-manager'))->get(route('training.show', $training->id))->assertOk()
            ->assertSee('Mark student ready for exam');
    }

    #[Test]
    public function the_extra_text_per_area_lives_on_the_email_templates_page(): void
    {
        $admin = $this->staff('admin');
        $this->actingAs($admin)->get(route('admin.templates'))->assertRedirect(route('vatssa.admin.templates'));
        $this->actingAs($admin)->get(route('admin.templates.area', $this->area->id))->assertRedirect(route('vatssa.admin.templates', ['area' => $this->area->id]));
        $this->actingAs($admin)->get(route('vatssa.admin.templates'))->assertOk()->assertSee('Extra text per area')->assertSee($this->area->name)->assertSee('Request received (always first)');

        $this->actingAs($admin)->post(route('vatssa.admin.templates.area'), ['area' => $this->area->id, 'template_newreq' => "Join our Discord.\n\nRead the handbook.", 'template_newmentor' => '  ', 'template_pretraining' => 'Book the familiarisation.'])
            ->assertRedirect(route('vatssa.admin.templates', ['area' => $this->area->id]));
        $area = $this->area->fresh();
        $this->assertSame("Join our Discord.\n\nRead the handbook.", $area->template_newreq);
        $this->assertNull($area->template_newmentor);
        $this->actingAs($admin)->get(route('vatssa.admin.templates', ['area' => $this->area->id]))->assertOk()
            ->assertSee('Extra text for ' . $this->area->name)->assertSee('Read the handbook.')->assertSee('2 of 3');

        $atm = $this->staff('atc-training-manager');
        $this->actingAs($atm)->get(route('vatssa.admin.templates'))->assertForbidden();
        $this->actingAs($atm)->post(route('vatssa.admin.templates.area'), ['area' => $this->area->id, 'template_newreq' => 'x'])->assertForbidden();
        $this->assertSame("Join our Discord.\n\nRead the handbook.", $this->area->fresh()->template_newreq);
    }

    #[Test]
    public function the_area_text_goes_under_the_matching_student_emails_only(): void
    {
        $this->area->forceFill(['template_newreq' => 'AREA-NEWREQ', 'template_newmentor' => 'AREA-MENTOR', 'template_pretraining' => 'AREA-PRE'])->save();
        $training = $this->training(TrainingStatus::IN_QUEUE)->load('area');
        $vars = ['rating' => 'S2', 'area' => 'Area', 'wait' => '3 weeks', 'mentor' => 'Pieter', 'moodle_step' => '', 'course_link' => 'x'];
        $html = fn (string $key, $to) => (new VatssaTemplatedNotification($training, $key, $vars))->toMail($to)->render();

        $this->assertStringContainsString('AREA-NEWREQ', $html('request_received', $training->user));
        $this->assertStringNotContainsString('AREA-MENTOR', $html('request_received', $training->user));
        $this->assertStringContainsString('AREA-MENTOR', $html('mentor_assigned', $training->user));
        $this->assertStringContainsString('AREA-PRE', $html('theory_passed', $training->user));
        $this->assertStringContainsString('AREA-PRE', $html('theory_already_passed', $training->user));
        $this->assertStringNotContainsString('AREA-', $html('enrolled', $training->user));
        // A mentor's copy never carries the student's area text.
        $this->assertStringNotContainsString('AREA-', $html('mentor_assigned', $this->staff('mentor')));
    }

    // No-shows (6 Dec) -------------------------------------------------------------------------------

    #[Test]
    public function a_no_show_cannot_be_added_on_the_waiting_list(): void
    {
        $training = $this->training(TrainingStatus::PRE_TRAINING);
        VatssaTrainingMeta::for($training)->forceFill(['theory_state' => VatssaTrainingMeta::PASSED, 'queue_date' => now()->subWeek()])->save();
        $coordinator = $this->staff('pipeline-coordinator');

        $this->actingAs($coordinator)->get(route('training.show', $training->id))->assertOk()->assertDontSee('id="vtNoShowAdd"', false);
        $this->post(route('vatssa.training.no-show', $training->id), ['session_on' => now()->toDateString()])
            ->assertSessionHasErrors();
        $this->assertSame(0, VatssaNoShow::countFor($training->id));
    }

    #[Test]
    public function every_training_page_has_a_tasks_tab_with_closed_tasks_too(): void
    {
        [$training] = $this->active();
        VatssaRequest::create(['training_id' => $training->id, 'user_id' => $training->user_id, 'type' => 'other', 'message' => 'Closed one', 'created_by' => 0,
            'status' => VatssaRequest::DONE, 'closed_at' => now()]);
        VatssaRequest::create(['training_id' => $training->id, 'user_id' => $training->user_id, 'type' => 'other', 'message' => 'Still open', 'created_by' => 0]);

        $this->actingAs($this->staff('admin'))->get(route('training.show', $training->id))->assertOk()
            ->assertSee('data-vt-tab="Tasks"', false)->assertSee('Closed one')->assertSee('Still open');
    }

    #[Test]
    public function the_waiting_list_on_open_requests_is_one_list_by_queue_date(): void
    {
        // S2 is created first, so creation order and pipeline order both say S2: only the queue date puts S3 first.
        $s2 = $this->training(TrainingStatus::PRE_TRAINING);
        $this->travel(1)->minutes();
        $s3 = $this->training(TrainingStatus::PRE_TRAINING, $this->s3);
        VatssaTrainingMeta::for($s3)->forceFill(['theory_state' => VatssaTrainingMeta::PASSED, 'queue_date' => now()->subDays(60)])->save();
        VatssaTrainingMeta::for($s2)->forceFill(['theory_state' => VatssaTrainingMeta::PASSED, 'queue_date' => now()->subDays(10)])->save();

        $html = $this->actingAs($this->staff('admin'))->get(route('requests'))->assertOk()->getContent();
        $section = substr($html, strpos($html, 'Waiting for a mentor'));
        $this->assertLessThan(strpos($section, $s2->user->name), strpos($section, $s3->user->name),
            'S3 waited longer, so it comes before S2 although S2 is the lower pipeline.');
    }

    #[Test]
    public function coordinators_record_no_shows_as_a_plain_count_and_the_student_is_emailed_each_time(): void
    {
        config(['vatssa.theory_automation' => true]);
        [$training, $mentor] = $this->active();
        $coordinator = $this->staff('pipeline-coordinator');

        // A mentor sees the count but cannot add one; the student cannot either.
        $this->actingAs($mentor)->get(route('training.show', $training->id))->assertOk()->assertSee('No-shows')->assertDontSee('id="vtNoShowAdd"', false);
        $this->post(route('vatssa.training.no-show', $training->id), ['session_on' => now()->toDateString()])->assertForbidden();
        $this->actingAs($training->user)->post(route('vatssa.training.no-show', $training->id), ['session_on' => now()->toDateString()])->assertForbidden();

        $this->actingAs($coordinator)->get(route('training.show', $training->id))->assertOk()->assertSee('id="vtNoShowAdd"', false);
        $this->post(route('vatssa.training.no-show', $training->id), ['session_on' => now()->addDay()->toDateString()])->assertSessionHasErrors('session_on');
        $this->post(route('vatssa.training.no-show', $training->id), ['session_on' => now()->subDays(2)->toDateString(), 'note' => 'Agreed in the thread'])->assertSessionHasNoErrors();
        $this->assertSame(1, VatssaNoShow::countFor($training->id));
        $this->assertTrue($training->activities()->where('comment', 'like', 'No-show recorded for the session of%1 no-show on this training. Agreed in the thread')->exists());

        // The second comes from the mentor's request: Done records it.
        $req = VatssaRequest::create(['training_id' => $training->id, 'user_id' => $training->user_id, 'type' => 'no_show', 'message' => 'Missed Tuesday 19:00', 'created_by' => $mentor->id]);
        $this->post(route('vatssa.requests.done', $req->id))->assertSessionHasNoErrors();
        $this->assertSame(2, VatssaNoShow::countFor($training->id));
        $this->assertSame($req->id, (int) VatssaNoShow::latest('id')->first()->request_id);

        // Any number: no limit, no task, the training stays open.
        $this->post(route('vatssa.training.no-show', $training->id), ['session_on' => now()->toDateString()]);
        $this->post(route('vatssa.training.no-show', $training->id), ['session_on' => now()->toDateString()]);
        $this->assertSame(TrainingStatus::ACTIVE_TRAINING, $training->fresh()->status);
        $this->assertSame(0, VatssaRequest::open()->where('training_id', $training->id)->where('type', 'other')->count());
        $this->get(route('training.show', $training->id))->assertOk()->assertDontSee(' of 3');

        // One email per no-show, each naming the policy and the count.
        $sent = collect(Notification::sent($training->user, VatssaTemplatedNotification::class))->filter(fn ($n) => $n->key === 'no_show_recorded');
        $this->assertCount(4, $sent);
        $mail = app(VatssaMessageTemplates::class)->render('no_show_recorded', app(VatssaTrainingMail::class)->vars($training) + ['session' => '04/12/2026', 'no_shows' => '2 no-shows']);
        $text = implode(' ', $mail['lines']);
        $this->assertStringContainsString('VATSSA ATC Training Policy', $text);
        $this->assertStringContainsString('04/12/2026', $text);
        $this->assertStringContainsString('You now have 2 no-shows on this training', $text);
    }

    #[Test]
    public function a_no_show_is_removed_with_a_reason_and_kept_on_record(): void
    {
        [$training, $mentor] = $this->active();
        $coordinator = $this->staff('pipeline-coordinator');
        $noShow = app(VatssaNoShows::class)->add($training, now()->subDay(), null, $coordinator);
        $other = $this->active()[0];

        $this->actingAs($mentor)->post(route('vatssa.training.no-show.remove', [$training->id, $noShow->id]), ['reason' => 'Mentor was late'])->assertForbidden();
        $this->actingAs($coordinator)->post(route('vatssa.training.no-show.remove', [$training->id, $noShow->id]), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post(route('vatssa.training.no-show.remove', [$other->id, $noShow->id]), ['reason' => 'Wrong training'])->assertNotFound();
        $this->post(route('vatssa.training.no-show.remove', [$training->id, $noShow->id]), ['reason' => 'Mentor cancelled late'])->assertSessionHasNoErrors();

        $this->assertSame(0, VatssaNoShow::countFor($training->id));
        $this->assertNotNull($noShow->fresh()->removed_at);
        $this->assertTrue($training->activities()->where('comment', 'like', 'No-show removed%0 no-shows on this training now. Reason: Mentor cancelled late')->exists());
        $this->post(route('vatssa.training.no-show.remove', [$training->id, $noShow->id]), ['reason' => 'Again'])->assertNotFound();
        $this->get(route('training.show', $training->id))->assertOk()->assertSee('Mentor cancelled late');
    }

    #[Test]
    public function declining_a_no_show_request_counts_nothing(): void
    {
        [$training, $mentor] = $this->active();
        $req = VatssaRequest::create(['training_id' => $training->id, 'user_id' => $training->user_id, 'type' => 'no_show', 'message' => 'Missed it', 'created_by' => $mentor->id]);
        $this->actingAs($this->staff('pipeline-coordinator'))->post(route('vatssa.requests.decline', $req->id), ['note' => 'Session was not agreed 24 hours ahead'])->assertSessionHasNoErrors();
        $this->assertSame(0, VatssaNoShow::countFor($training->id));
    }

    #[Test]
    public function the_student_sees_no_show_dates_but_not_staff_notes(): void
    {
        [$training, $mentor] = $this->active();
        $coordinator = $this->staff('pipeline-coordinator');
        $kept = app(VatssaNoShows::class)->add($training, now()->subDays(3), 'Rude in the thread', $coordinator);
        $gone = app(VatssaNoShows::class)->add($training, now()->subDays(2), null, $coordinator);
        app(VatssaNoShows::class)->remove($gone, 'Mentor cancelled late', $coordinator);

        $this->actingAs($training->user)->get(route('training.show', $training->id))->assertOk()
            ->assertSee('id="vtNoShows"', false)->assertDontSee('Rude in the thread')->assertDontSee('Mentor cancelled late');
        $this->actingAs($mentor)->get(route('training.show', $training->id))->assertOk()->assertSee('Rude in the thread')->assertSee('Mentor cancelled late');
    }

    #[Test]
    public function a_no_show_request_on_a_closed_training_records_nothing(): void
    {
        config(['vatssa.theory_automation' => true]);
        [$training, $mentor] = $this->active();
        $req = VatssaRequest::create(['training_id' => $training->id, 'user_id' => $training->user_id, 'type' => 'no_show', 'message' => 'Missed it', 'created_by' => $mentor->id]);
        DB::table('trainings')->where('id', $training->id)->update(['status' => TrainingStatus::CLOSED_BY_STAFF->value, 'closed_at' => now()]);

        $this->actingAs($this->staff('admin'))->post(route('vatssa.requests.done', $req->id))->assertSessionHasErrors();
        $this->assertSame(0, VatssaNoShow::where('training_id', $training->id)->count());
        $this->assertSame(VatssaRequest::OPEN, $req->fresh()->status);
        Notification::assertNotSentTo($training->user, VatssaTemplatedNotification::class, fn ($n) => $n->key === 'no_show_recorded');
    }

    #[Test]
    public function mentor_emails_go_to_the_mentors_work_address(): void
    {
        [$training, $mentor] = $this->active();
        $mentor->forceFill(['setting_workmail_address' => 'mentor@work.example'])->save();
        $mail = (new VatssaTemplatedNotification($training, 'mentor_new_student', app(VatssaTrainingMail::class)->vars($training)))->toMail($mentor);
        $this->assertTrue($mail->hasTo('mentor@work.example'));
        $this->assertFalse($mail->hasTo($mentor->email));
    }

    #[Test]
    public function the_moodle_link_dialog_is_only_on_the_page_for_admins(): void
    {
        $training = $this->training(TrainingStatus::IN_QUEUE);
        $this->actingAs($this->staff('atc-training-manager'))->get(route('training.show', $training->id))->assertOk()->assertDontSee('id="vtLink"', false);
        $this->actingAs($this->staff('admin'))->get(route('training.show', $training->id))->assertOk()->assertSee('id="vtLink"', false);
    }

    #[Test]
    public function a_left_over_discord_override_never_attaches_to_another_member(): void
    {
        VatssaTheoryStage::$pendingDiscordOverride = ['by' => $this->staff('admin')->id, 'user' => 999999, 'reason' => 'Left over'];
        $training = $this->training(TrainingStatus::IN_QUEUE);
        $this->assertNull(VatssaTrainingMeta::peek($training)->discord_override_by);
        $this->assertNull(VatssaTheoryStage::$pendingDiscordOverride);
    }
}
