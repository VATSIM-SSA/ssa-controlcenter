<?php

namespace Database\Factories;

use App\Models\VatssaTrainingMeta;
use App\Models\Training;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * VATSSA theory stage.
 *
 * @extends Factory<VatssaTrainingMeta>
 */
class VatssaTrainingMetaFactory extends Factory
{
    protected $model = VatssaTrainingMeta::class;

    public function definition(): array
    {
        return [
            'training_id' => Training::factory(),
            'theory_state' => VatssaTrainingMeta::NOT_PASSED,
            'moodle_sync_state' => 'pending',
        ];
    }

    /** Theory passed: on the waiting list since $daysAgo. */
    public function passed(int $daysAgo = 30): static
    {
        return $this->state(['theory_state' => VatssaTrainingMeta::PASSED, 'theory_state_at' => now()->subDays($daysAgo),
            'queue_date' => now()->subDays($daysAgo), 'enrolled' => true, 'moodle_sync_state' => 'ok']);
    }

    public function overridden(string $reason = 'Passed elsewhere'): static
    {
        return $this->state(['theory_state' => VatssaTrainingMeta::OVERRIDDEN, 'theory_state_reason' => $reason, 'override_scope' => 'permanent',
            'theory_state_at' => now(), 'queue_date' => now(), 'enrolled' => true, 'moodle_sync_state' => 'skipped']);
    }

    /** On the priority list: lost a mentor $daysAgo. */
    public function priority(int $daysAgo = 3): static
    {
        return $this->passed(60)->state(['mentor_lost_at' => now()->subDays($daysAgo), 'priority_reason' => 'Lost their mentor']);
    }

    public function paused(int $days = 14): static
    {
        return $this->passed(60)->state(['paused_until' => now()->addDays($days)->toDateString(), 'pause_reason' => 'Exams']);
    }
}
