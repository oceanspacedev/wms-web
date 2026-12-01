<?php

namespace Database\Factories;

use App\Models\DealerAlias;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DealerAlias>
 */
class DealerAliasFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'courier_dealer' => fake()->company(),
            'report_dealer' => fake()->unique()->company(),
            'source' => DealerAlias::SOURCE_MANUAL,
        ];
    }
}
