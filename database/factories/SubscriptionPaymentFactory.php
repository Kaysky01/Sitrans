<?php

namespace Database\Factories;

use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SubscriptionPayment>
 */
class SubscriptionPaymentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'status' => SubscriptionPayment::STATUS_PAID,
            'months' => 1,
            'days' => 30,
            'amount' => 149000,
            'method' => 'Transfer bank',
            'period_start' => now(),
            'period_end' => now()->addDays(30),
            'paid_at' => now(),
        ];
    }

    public function pending(): static
    {
        return $this->state(fn (): array => [
            'status' => SubscriptionPayment::STATUS_PENDING,
            'period_start' => null,
            'period_end' => null,
            'paid_at' => null,
        ]);
    }
}
