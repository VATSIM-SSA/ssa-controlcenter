<?php

namespace Tests\Feature;

use App\Console\Commands\VatssaTheoryImportOld;
use App\Helpers\TrainingStatus;
use App\Models\Area;
use App\Models\Rating;
use App\Models\Training;
use App\Models\User;
use App\Models\VatssaArchivedExamResult;
use App\Models\VatssaTheoryExam;
use App\Models\VatssaTheoryResult;
use App\Models\VatssaTrainingMeta;
use App\Services\VatssaTheoryStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * VATSSA: old, archived exam results (4 Dec). Imported as a record only; the backfill turns an old
 * pass into Pass by override for trainings open at go-live.
 */
class VatssaTheoryImportOldTest extends TestCase
{
    use RefreshDatabase;

    private Area $area;

    private Rating $rating;

    private string $csv;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['vatssa.theory_stage' => false, 'vatssa.theory_automation' => false]);
        $this->area = Area::factory()->create();
        $this->rating = Rating::factory()->create(['vatsim_rating' => 3, 'name' => 'S2']);
        VatssaTheoryExam::create(['rating_id' => $this->rating->id, 'moodle_course_id' => 10, 'moodle_quiz_id' => 100, 'override_group_id' => 7]);
        $this->csv = sys_get_temp_dir() . DIRECTORY_SEPARATOR . '[ARCHIVED] S2 Theory Exam-S2 Theory Exam-grades.csv';
    }

    protected function tearDown(): void
    {
        @unlink($this->csv);
        parent::tearDown();
    }

    /**
     * A Moodle results export: BOM, Grade/20, a double space in the date, the "Overall average" line.
     *
     * @param  list<array{0: int, 1: string, 2: string, 3: string}>  $rows  [CID, Status, Completed, Grade]
     */
    private function writeCsv(array $rows): void
    {
        $lines = ["\xEF\xBB\xBFLast name,First name,Username,Status,Started,Completed,Duration,Grade/20,Q. 1 /1"];
        foreach ($rows as [$cid, $status, $completed, $grade]) {
            $lines[] = 'Doe,Jo,' . $cid . ',' . $status . ',"1 August 2022  10:00 AM","' . $completed . '",5 mins,' . $grade . ',1';
        }
        $lines[] = 'Overall average,,,,,,,15.5,0.5';
        file_put_contents($this->csv, implode("\n", $lines) . "\n");
    }

    private function trainingFor(int $cid, TrainingStatus $status): Training
    {
        $user = User::factory()->create(['id' => $cid]);
        $training = Training::factory()->create(['user_id' => $user->id, 'area_id' => $this->area->id, 'status' => $status->value, 'type' => 1]);
        $training->ratings()->attach($this->rating->id);

        return $training->fresh();
    }

    #[Test]
    public function the_import_keeps_finished_graded_attempts_and_is_repeat_safe(): void
    {
        $this->writeCsv([
            [1000001, 'Finished', '9 August 2022  12:02 PM', '16'],
            [1000002, 'Finished', '10 August 2022  1:15 PM', '15'],
            [1000003, 'In progress', '-', '-'],
            [1000004, 'Finished', '11 August 2022  9:00 AM', '-'],
        ]);

        $this->artisan('vatssa:theory-import-old', ['file' => $this->csv, '--rating' => 's2', '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, VatssaArchivedExamResult::count());

        $this->artisan('vatssa:theory-import-old', ['file' => $this->csv, '--rating' => 'S2'])->assertSuccessful();
        $this->artisan('vatssa:theory-import-old', ['file' => $this->csv, '--rating' => 'S2'])->assertSuccessful();
        $this->assertSame(2, VatssaArchivedExamResult::count());

        $pass = VatssaArchivedExamResult::where('user_id', 1000001)->first();
        $this->assertTrue($pass->passed, '16/20 is 80%: a pass.');
        $this->assertSame('[ARCHIVED] S2 Theory Exam', $pass->exam);
        $this->assertSame('2022-08-09 10:02:00', $pass->finished_at->utc()->format('Y-m-d H:i:s'), 'Johannesburg time, stored in UTC.');
        $this->assertFalse(VatssaArchivedExamResult::where('user_id', 1000002)->first()->passed, '15/20 is a fail.');
        $this->assertSame(0, VatssaTheoryResult::count(), 'An old result is never a theory result.');
    }

    #[Test]
    public function an_unknown_rating_or_a_wrong_file_is_refused(): void
    {
        $this->writeCsv([[1000001, 'Finished', '9 August 2022  12:02 PM', '16']]);
        $this->artisan('vatssa:theory-import-old', ['file' => $this->csv, '--rating' => 'X9'])->assertFailed();
        file_put_contents($this->csv, "a,b,c\n1,2,3\n");
        $this->artisan('vatssa:theory-import-old', ['file' => $this->csv, '--rating' => 'S2'])->assertFailed();
        $this->assertSame(0, VatssaArchivedExamResult::count());
    }

    #[Test]
    public function the_backfill_gives_an_open_training_with_an_old_pass_pass_by_override_with_its_date(): void
    {
        $training = $this->trainingFor(1000001, TrainingStatus::PRE_TRAINING);
        $oldPass = Carbon::parse('2022-08-09 10:02:00');
        VatssaArchivedExamResult::create(['user_id' => 1000001, 'rating_id' => $this->rating->id, 'exam' => 'Old S2', 'grade' => 17,
            'max_grade' => 20, 'score_percent' => 85, 'passed' => true, 'finished_at' => $oldPass]);

        $this->artisan('vatssa:theory-backfill --skip-moodle')->assertSuccessful();

        $meta = VatssaTrainingMeta::find($training->id);
        $this->assertSame(VatssaTrainingMeta::OVERRIDDEN, $meta->theory_state);
        $this->assertSame(VatssaTrainingMeta::OLD_EXAM, $meta->theory_state_reason);
        $this->assertSame('training', $meta->override_scope);
        $this->assertSame($oldPass->toDateTimeString(), Carbon::parse($meta->theory_state_at)->toDateTimeString());
        $this->assertSame(TrainingStatus::PRE_TRAINING, $training->fresh()->status, 'Keeps its place on the waiting list.');
        $this->assertSame(Carbon::parse($training->created_at)->toDateString(), Carbon::parse($meta->queue_date)->toDateString(),
            'Queue date: the later of the application and the old pass.');
        $this->assertDatabaseMissing('vatssa_requests', ['training_id' => $training->id, 'message' => 'Migration: the theory was ticked as done before the Moodle link, but Moodle has no pass for this student. Check it, then keep it (Pass by override is already set) or use Back to the Theory stage.']);
    }

    #[Test]
    public function an_old_fail_or_a_pass_for_another_rating_does_not_count(): void
    {
        $failed = $this->trainingFor(1000002, TrainingStatus::PRE_TRAINING);
        VatssaArchivedExamResult::create(['user_id' => 1000002, 'rating_id' => $this->rating->id, 'exam' => 'Old S2', 'grade' => 15,
            'max_grade' => 20, 'score_percent' => 75, 'passed' => false, 'finished_at' => now()->subYears(3)]);
        $other = Rating::factory()->create(['vatsim_rating' => 2, 'name' => 'S1']);
        $elsewhere = $this->trainingFor(1000003, TrainingStatus::PRE_TRAINING);
        VatssaArchivedExamResult::create(['user_id' => 1000003, 'rating_id' => $other->id, 'exam' => 'Old S1', 'grade' => 20,
            'max_grade' => 20, 'score_percent' => 100, 'passed' => true, 'finished_at' => now()->subYears(3)]);

        $this->artisan('vatssa:theory-backfill --skip-moodle')->assertSuccessful();

        foreach ([$failed, $elsewhere] as $training) {
            $this->assertSame(VatssaTrainingMeta::NOT_PASSED, VatssaTrainingMeta::find($training->id)->theory_state);
            $this->assertSame(TrainingStatus::IN_QUEUE, $training->fresh()->status);
        }
    }

    #[Test]
    public function a_pass_in_the_current_exam_wins_over_an_old_one(): void
    {
        $training = $this->trainingFor(1000004, TrainingStatus::PRE_TRAINING);
        VatssaArchivedExamResult::create(['user_id' => 1000004, 'rating_id' => $this->rating->id, 'exam' => 'Old S2', 'grade' => 18,
            'max_grade' => 20, 'score_percent' => 90, 'passed' => true, 'finished_at' => now()->subYears(3)]);
        VatssaTheoryResult::create(['user_id' => 1000004, 'rating_id' => $this->rating->id, 'moodle_quiz_id' => 100, 'moodle_attempt_id' => 1,
            'attempt_number' => 1, 'score_percent' => 85, 'passed' => true, 'finished_at' => now()->subDay(), 'source' => 'moodle']);

        $this->artisan('vatssa:theory-backfill --skip-moodle')->assertSuccessful();

        $meta = VatssaTrainingMeta::find($training->id);
        $this->assertSame(VatssaTrainingMeta::PASSED, $meta->theory_state);
        $this->assertNull($meta->theory_state_reason);
    }

    #[Test]
    public function the_member_page_shows_old_exams_as_a_record(): void
    {
        $training = $this->trainingFor(1000005, TrainingStatus::PRE_TRAINING);
        VatssaArchivedExamResult::create(['user_id' => 1000005, 'rating_id' => $this->rating->id, 'exam' => '[ARCHIVED] S2 Theory Exam',
            'grade' => 17, 'max_grade' => 20, 'score_percent' => 85, 'passed' => true, 'finished_at' => now()->subYears(3)]);

        $html = view('vatssa.user.theory-card', ['user' => $training->user])->render();
        $this->assertStringContainsString('Old exams', $html);
        $this->assertStringContainsString('[ARCHIVED] S2 Theory Exam', $html);
        $this->assertStringContainsString('17/20', $html);
    }

    #[Test]
    public function attempts_in_the_same_minute_stay_apart_and_commas_in_dates_are_read(): void
    {
        $this->writeCsv([
            [1000001, 'Finished', '9 August 2022  12:02 PM', '12'],
            [1000001, 'Finished', '9 August 2022  12:02 PM', '17'],
            [1000002, 'Finished', '10 August 2022, 1:15 PM', '18'],
        ]);

        Artisan::call('vatssa:theory-import-old', ['file' => $this->csv, '--rating' => 'S2', '--dry-run' => true]);
        $this->assertMatchesRegularExpression('/Would be new rows\s*\|\s*3\s*\|/', Artisan::output(), 'A dry run counts the new rows.');
        $this->assertSame(0, VatssaArchivedExamResult::count());
        $this->artisan('vatssa:theory-import-old', ['file' => $this->csv, '--rating' => 'S2'])->assertSuccessful();
        $this->artisan('vatssa:theory-import-old', ['file' => $this->csv, '--rating' => 'S2'])->assertSuccessful();

        $this->assertSame([12.0, 17.0], VatssaArchivedExamResult::where('user_id', 1000001)->orderBy('grade')->pluck('grade')->all(),
            'The later attempt in the same minute no longer overwrites the first.');
        $this->assertTrue(VatssaArchivedExamResult::where('user_id', 1000002)->value('passed'), 'A comma in the date is read.');
        $this->assertSame(3, VatssaArchivedExamResult::count());
    }

    #[Test]
    public function deleting_a_member_deletes_their_old_exams(): void
    {
        VatssaArchivedExamResult::factory()->passed()->create(['user_id' => 1000009, 'rating_id' => $this->rating->id]);
        VatssaTheoryStage::forgetMember(1000009, true);
        $this->assertSame(0, VatssaArchivedExamResult::where('user_id', 1000009)->count());
    }

    #[Test]
    public function the_import_and_the_backfill_never_run_together(): void
    {
        $this->writeCsv([[1000001, 'Finished', '9 August 2022  12:02 PM', '16']]);
        $lock = Cache::lock(VatssaTheoryImportOld::LOCK, 60);
        $this->assertTrue($lock->get());

        $this->artisan('vatssa:theory-import-old', ['file' => $this->csv, '--rating' => 'S2'])->assertFailed();
        $this->artisan('vatssa:theory-backfill --skip-moodle')->assertFailed();
        $this->assertSame(0, VatssaArchivedExamResult::count());

        $lock->release();
        $this->artisan('vatssa:theory-import-old', ['file' => $this->csv, '--rating' => 'S2'])->assertSuccessful();
    }

    #[Test]
    public function a_later_export_in_another_order_or_with_fewer_rows_overwrites_nothing(): void
    {
        $this->writeCsv([[1000001, 'Finished', '9 August 2022  12:02 PM', '12'], [1000001, 'Finished', '9 August 2022  12:02 PM', '17']]);
        $this->artisan('vatssa:theory-import-old', ['file' => $this->csv, '--rating' => 'S2'])->assertSuccessful();

        $this->writeCsv([[1000001, 'Finished', '9 August 2022  12:02 PM', '17']]);
        $this->artisan('vatssa:theory-import-old', ['file' => $this->csv, '--rating' => 'S2'])->assertSuccessful();
        $this->writeCsv([[1000001, 'Finished', '9 August 2022  12:02 PM', '17'], [1000001, 'Finished', '9 August 2022  12:02 PM', '12']]);
        $this->artisan('vatssa:theory-import-old', ['file' => $this->csv, '--rating' => 'S2'])->assertSuccessful();

        $this->assertSame([12.0, 17.0], VatssaArchivedExamResult::where('user_id', 1000001)->orderBy('grade')->pluck('grade')->all());
    }

    #[Test]
    public function grades_that_round_alike_stay_two_attempts(): void
    {
        $this->writeCsv([[1000001, 'Finished', '9 August 2022  12:02 PM', '16.004'], [1000001, 'Finished', '9 August 2022  12:02 PM', '16.001']]);
        $this->artisan('vatssa:theory-import-old', ['file' => $this->csv, '--rating' => 'S2'])->assertSuccessful();
        $this->assertSame(2, VatssaArchivedExamResult::where('user_id', 1000001)->count());
    }
}
