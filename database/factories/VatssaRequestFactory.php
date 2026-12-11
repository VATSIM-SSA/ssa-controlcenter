<?php

namespace Database\Factories;

use App\Models\VatssaRequest;
use App\Models\Training;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * VATSSA theory stage.
 *
 * @extends Factory<VatssaRequest>
 */
class VatssaRequestFactory extends Factory
{
    protected $model = VatssaRequest::class;

    public function definition(): array
    {
        return [
            'training_id' => Training::factory(),
            'user_id' => fn (array $a) => Training::find($a['training_id'])?->user_id ?? User::factory(),
            'type' => 'other',
            'message' => $this->faker->sentence(),
            'created_by' => User::factory(),
            'status' => VatssaRequest::OPEN,
        ];
    }

    public function type(string $type): static
    {
        return $this->state(['type' => $type]);
    }

    public function leave(int $days = 14): static
    {
        return $this->state(['type' => 'loa', 'until' => now()->addDays($days)->toDateString()]);
    }

    public function done(): static
    {
        return $this->state(['status' => VatssaRequest::DONE, 'closed_at' => now()]);
    }
}
