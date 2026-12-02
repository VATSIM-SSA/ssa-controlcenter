<?php

namespace Tests\Feature;

use App\Helpers\InterestStatus;
use App\Helpers\TrainingStatus;
use App\Jobs\VatssaTheoryJob;
use App\Models\Area;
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
use App\Notifications\VatssaTemplatedNotification;
use App\Services\VatssaDiscordState;
use App\Services\VatssaPause;
use App\Services\VatssaTheory;
use App\Services\VatssaTheoryFlow;
use App\Services\VatssaTheoryStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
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
    public function one_quiz_belongs_to_one_rating(): void
    {
        $this->actingAs($this->staff('admin'));
        $this->post(route('vatssa.admin.theory-exams.save'), ['rating_id' => $this->s3->id, 'moodle_course_id' => 11, 'moodle_quiz_id' => 100])->assertSessionHasErrors('moodle_quiz_id');
        $this->post(route('vatssa.admin.theory-exams.save'), ['rating_id' => $this->s2->id, 'moodle_course_id' => 12, 'moodle_quiz_id' => 100])->assertSessionHasNoErrors();
    }
}
