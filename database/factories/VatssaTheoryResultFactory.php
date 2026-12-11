<?php

namespace Database\Factories;

use App\Models\VatssaTheoryResult;
use App\Models\Rating;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * VATSSA theory stage.
 *
 * @extends Factory<VatssaTheoryResult>
 */
class VatssaTheoryResultFactory extends Factory
{
    protected $model = VatssaTheoryResult::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'rating_id' => Rating::factory(),
            'moodle_quiz_id' => $this->faker->numberBetween(1, 9000),
            'moodle_attempt_id' => $this->faker->unique()->numberBetween(1, 9999999),
            'attempt_number' => 1,
            'score_percent' => $this->faker->randomFloat(2, 40, 69),
            'passed' => false,
            'finished_at' => now()->subDay(),
            'source' => 'moodle',
        ];
    }

    public function passed(): static
    {
        return $this->state(['passed' => true, 'score_percent' => 85.0]);
    }

    /** A pass recorded by a theory override: no Moodle attempt. */
    public function override(string $reason = 'Passed elsewhere'): static
    {
        return $this->state(['passed' => true, 'source' => 'override', 'moodle_attempt_id' => null, 'moodle_quiz_id' => null,
            'attempt_number' => null, 'score_percent' => null, 'override_by' => User::factory(), 'override_reason' => $reason]);
    }
}
