<?php

namespace Database\Factories;

use App\Models\OrganizationalUnit;
use App\Models\Position;
use Illuminate\Database\Eloquent\Factories\Factory;

class EmployeeFactory extends Factory
{
    public function definition(): array
    {
        return [
            'employee_number' => fake()->unique()->bothify('EMP-###??'),
            'full_name' => fake()->name(),
            'organizational_unit_id' => OrganizationalUnit::factory(),
            'position_id' => Position::factory(),
            'employment_status' => 'Aktif',
            'active' => true,
        ];
    }
}
