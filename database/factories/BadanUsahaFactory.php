<?php

namespace Database\Factories;

use App\Models\BadanUsaha;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BadanUsaha>
 */
class BadanUsahaFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->lexify('??????? ????');

        return [
            'kode' => fake()->unique()->bothify('BU###'),
            'nama' => 'PT. '.strtoupper($name),
            'aliases' => [strtoupper($name)],
            'is_active' => true,
        ];
    }
}
