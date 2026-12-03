<?php

namespace Database\Factories;

use App\Models\VatssaEmailLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * VATSSA theory stage.
 *
 * @extends Factory<VatssaEmailLog>
 */
class VatssaEmailLogFactory extends Factory
{
    protected $model = VatssaEmailLog::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'training_id' => null,
            'to_address' => $this->faker->safeEmail(),
            'subject' => 'Training request received',
            'body' => null,
            'source' => null,
            'category' => 'other',
            'sent_at' => now(),
        ];
    }
}
