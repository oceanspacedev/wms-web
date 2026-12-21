<?php

namespace Database\Factories;

use App\Models\DealerReturnCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DealerReturnCategory> */
class DealerReturnCategoryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->bothify('RT-####'),
            'name' => fake()->words(3, true),
            'is_active' => true,
            'modes' => fn (array $attributes): array => DealerReturnCategory::defaultModes($attributes['code']),
            'extras' => [],
        ];
    }
}
