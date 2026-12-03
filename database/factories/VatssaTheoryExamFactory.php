<?php

namespace Database\Factories;

use App\Models\VatssaTheoryExam;
use App\Models\Rating;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * VATSSA theory stage.
 *
 * @extends Factory<VatssaTheoryExam>
 */
class VatssaTheoryExamFactory extends Factory
{
    protected $model = VatssaTheoryExam::class;

    public function definition(): array
    {
        return [
            'rating_id' => Rating::factory(),
            'moodle_course_id' => $this->faker->unique()->numberBetween(2, 9000),
            'moodle_quiz_id' => $this->faker->unique()->numberBetween(1, 9000),
            'moodle_cmid' => $this->faker->numberBetween(1, 9000),
            'override_group_id' => null,
            'lower_course_ids' => [],
            'active' => true,
        ];
    }

    /** Every type but Standard goes into this Moodle group, which opens the exam without the course. */
    public function withOverrideGroup(int $groupId = 7): static
    {
        return $this->state(['override_group_id' => $groupId]);
    }
}
