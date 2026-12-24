<?php

namespace Database\Factories;

use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderArsipLink;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PurchaseOrderArsipLink>
 */
class PurchaseOrderArsipLinkFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'purchase_order_id' => PurchaseOrder::factory(),
            'arsip_program_id' => (string) fake()->unique()->numberBetween(1, 99999),
            'po_sj_number' => fake()->numerify('26##00####'),
            'status' => PurchaseOrderArsipLink::STATUS_PENDING,
        ];
    }

    public function sent(): static
    {
        return $this->state(fn (): array => [
            'status' => PurchaseOrderArsipLink::STATUS_SENT,
            'sent_at' => now(),
        ]);
    }

    public function failed(string $message = 'SCM Arsip menolak foto (HTTP 422).'): static
    {
        return $this->state(fn (): array => [
            'status' => PurchaseOrderArsipLink::STATUS_FAILED,
            'error_message' => $message,
        ]);
    }
}
