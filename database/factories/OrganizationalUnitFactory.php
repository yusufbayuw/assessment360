<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class OrganizationalUnitFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->bothify('UNIT-###??'),
            'name' => 'Unit '.fake()->word(),
            'type' => 'Departemen',
            'active' => true,
        ];
    }
}
