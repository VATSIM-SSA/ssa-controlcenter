<?php

namespace Database\Factories;

use App\Models\VatssaQueueDateChange;
use App\Models\Training;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * VATSSA theory stage.
 *
 * @extends Factory<VatssaQueueDateChange>
 */
class VatssaQueueDateChangeFactory extends Factory
{
    protected $model = VatssaQueueDateChange::class;

    public function definition(): array
    {
        return [
            'training_id' => Training::factory(),
            'old_date' => now()->subDays(20),
            'new_date' => now()->subDays(40),
            'reason' => 'Put back after a staff mistake',
            'changed_by' => User::factory(),
        ];
    }
}
