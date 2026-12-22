<?php

namespace Database\Seeders;

use App\Helpers\TrainingStatus;
use App\Models\Area;
use App\Models\Rating;
use App\Models\Training;
use App\Models\User;
use App\Models\VatssaArchivedExamResult;
use App\Models\VatssaRequest;
use App\Models\VatssaTheoryExam;
use App\Models\VatssaTheoryResult;
use App\Models\VatssaTrainingMeta;
use Illuminate\Database\Seeder;

/**
 * VATSSA theory stage fixtures: one training in every state the stage knows, so a dev or staging
 * database shows each list and dialog. Run it after VatssaSeeder, by hand:
 *
 *   php artisan db:seed --class=VatssaTheorySeeder
 *
 * DEV AND STAGING ONLY. The Moodle ids are made up: with VATSSA_THEORY_AUTOMATION on, enrolment
 * against a real Moodle fails for these, which is what the Moodle card shows.
 */
class VatssaTheorySeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command?->error('VatssaTheorySeeder never runs in production.');

            return;
        }

        $area = Area::first();
        $ratings = Rating::whereIn('name', ['S1', 'S2', 'S3', 'C1'])->get()->keyBy('name');
        if (! $area || $ratings->isEmpty()) {
            $this->command?->warn('Run VatssaSeeder (and the reference data migration) first: no area or ratings.');

            return;
        }

        // The exam map: one Moodle quiz per rating, every type but Standard in group 7.
        foreach ($ratings->values() as $i => $rating) {
            VatssaTheoryExam::updateOrCreate(['rating_id' => $rating->id], [
                'moodle_course_id' => 100 + $i, 'moodle_quiz_id' => 200 + $i, 'moodle_cmid' => 300 + $i, 'override_group_id' => 7, 'active' => true,
            ]);
        }
        $s2 = $ratings->get('S2') ?? $ratings->first();
        $mentor = User::whereHas('roleAssignments', fn ($q) => $q->where('role', 'mentor'))->first() ?? User::factory()->create();

        $make = function (TrainingStatus $status, int $type = 1) use ($area, $s2): Training {
            $training = Training::factory()->create(['user_id' => User::factory()->create()->id, 'area_id' => $area->id, 'status' => $status->value, 'type' => $type]);
            $training->ratings()->attach($s2->id);

            return $training;
        };

        // Theory stage: one with a failed attempt, one Refresh that may go straight to the exam.
        $theory = $make(TrainingStatus::IN_QUEUE);
        VatssaTrainingMeta::factory()->for($theory)->create();
        VatssaTheoryResult::factory()->create(['user_id' => $theory->user_id, 'rating_id' => $s2->id]);
        // An old, archived exam: a record on the member page, never a pass.
        VatssaArchivedExamResult::factory()->passed()->create(['user_id' => $theory->user_id, 'rating_id' => $s2->id]);
        VatssaTrainingMeta::factory()->for($make(TrainingStatus::IN_QUEUE, 2))->create();

        // Waiting list, two on the same day (the tie goes to whose theory was recorded first), and the priority list.
        foreach ([40, 20, 20] as $days) {
            VatssaTrainingMeta::factory()->passed($days)->for($make(TrainingStatus::PRE_TRAINING))->create();
        }
        VatssaTrainingMeta::factory()->priority()->for($make(TrainingStatus::ACTIVE_TRAINING))->create();

        // In training with a mentor, one with a solo request, and one on leave.
        $active = $make(TrainingStatus::ACTIVE_TRAINING);
        $active->mentors()->attach($mentor->id, ['expire_at' => now()->addYear()]);
        VatssaTrainingMeta::factory()->passed(90)->for($active)->create();
        VatssaRequest::factory()->for($active)->type('solo')->create(['user_id' => $active->user_id, 'created_by' => $mentor->id, 'message' => 'Ready for a solo on the tower.']);

        $paused = $make(TrainingStatus::ACTIVE_TRAINING);
        $paused->mentors()->attach($mentor->id, ['expire_at' => now()->addYear()]);
        $paused->forceFill(['paused_at' => now()])->save();
        VatssaTrainingMeta::factory()->paused()->for($paused)->create();

        // A Refresh whose mentor has said Ready to complete.
        $refresh = $make(TrainingStatus::ACTIVE_TRAINING, 2);
        $refresh->mentors()->attach($mentor->id, ['expire_at' => now()->addYear()]);
        VatssaTrainingMeta::factory()->overridden()->for($refresh)->create();
        VatssaRequest::factory()->for($refresh)->type('complete_ok')->create(['user_id' => $refresh->user_id, 'created_by' => $mentor->id, 'message' => 'Controls confidently again.']);

        $this->command?->info('Theory stage fixtures created.');
    }
}
