<?php

namespace Database\Factories;

use App\Models\Rating;
use App\Models\VatssaArchivedExamResult;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * VATSSA: an attempt at an old, archived Moodle exam (a record only).
 *
 * @extends Factory<VatssaArchivedExamResult>
 */
class VatssaArchivedExamResultFactory extends Factory
{
    protected $model = VatssaArchivedExamResult::class;

    public function definition(): array
    {
        $grade = $this->faker->numberBetween(10, 15);

        return [
            'user_id' => $this->faker->unique()->numberBetween(1000000, 1999999),
            'rating_id' => Rating::factory(),
            'exam' => '[ARCHIVED] S2 Theory Exam',
            'grade' => $grade,
            'max_grade' => 20,
            'score_percent' => $grade * 5,
            'passed' => false,
            'finished_at' => now()->subYears(3),
            'seq' => 0,
        ];
    }

    public function passed(): static
    {
        return $this->state(['grade' => 17, 'score_percent' => 85.0, 'passed' => true]);
    }
}
