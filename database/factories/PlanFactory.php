<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class PlanFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->slug(2),
            'name' => fake()->words(2, true),
            'price_cents' => 1000,
            'currency' => 'USD',
            'interval' => 'month',
            'active' => true,
        ];
    }
}
