<?php

namespace Database\Factories;

use App\Models\VatssaStaffAlert;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * VATSSA theory stage.
 *
 * @extends Factory<VatssaStaffAlert>
 */
class VatssaStaffAlertFactory extends Factory
{
    protected $model = VatssaStaffAlert::class;

    public function definition(): array
    {
        return [
            'kind' => 'moodle_failed',
            'message' => $this->faker->sentence(),
            'payload' => [],
            'state' => 'pending',
            'attempts' => 0,
        ];
    }
}
