<?php

namespace Database\Factories;

use App\Models\VatssaMessageTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * VATSSA theory stage.
 *
 * @extends Factory<VatssaMessageTemplate>
 */
class VatssaMessageTemplateFactory extends Factory
{
    protected $model = VatssaMessageTemplate::class;

    public function definition(): array
    {
        return [
            'key' => 'resumed',
            'subject' => 'Your training has resumed',
            'body' => 'Your {rating} training has resumed.',
            'updated_by' => null,
        ];
    }
}
