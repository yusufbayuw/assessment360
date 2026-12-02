<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class ReviewerCategoryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->bothify('CAT-###??'),
            'name' => fake()->word(),
            'is_self' => false,
            'active' => true,
        ];
    }
}
