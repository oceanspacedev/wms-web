<?php

namespace Database\Factories;

use App\Models\DealerReturn;
use App\Models\Depo;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DealerReturn> */
class DealerReturnFactory extends Factory
{
    public function definition(): array
    {
        return ['depo_id' => Depo::factory(), 'depo_name' => fn (array $attributes): string => Depo::findOrFail($attributes['depo_id'])->label(),
            'dealer' => fake()->company(), 'dealer_code' => fake()->bothify('DL-####'), 'pic' => fake()->name(), 'phone' => '081234567890',
            'invoice' => fake()->bothify('INV-####'), 'purchased_at' => today(), 'brand' => 'Xiaomi', 'product' => 'Redmi Note 14',
            'imei' => fake()->unique()->numerify('###############'), 'category' => 'DOA', 'complaint' => 'Unit tidak menyala.',
            'history' => [], 'evidence' => [], 'status' => 'pending'];
    }
}
