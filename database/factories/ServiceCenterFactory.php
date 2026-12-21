<?php

namespace Database\Factories;

use App\Models\ServiceCenter;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ServiceCenter> */
class ServiceCenterFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => 'Service Center '.fake()->city(),
            'address' => fake()->streetAddress(),
            'whatsapp' => '6281234567890',
            'is_active' => true,
        ];
    }
}
