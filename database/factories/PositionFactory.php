<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class PositionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->bothify('POS-###??'),
            'name' => fake()->jobTitle(),
            'category' => 'Staf',
            'level' => 1,
            'active' => true,
        ];
    }
}
