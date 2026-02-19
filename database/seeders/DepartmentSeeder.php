<?php

namespace Database\Seeders;

use App\Models\Department;
use Illuminate\Database\Seeder;

class DepartmentSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $departments = [
            ['name' => '護理部', 'sort_order' => 1],
            ['name' => '諮詢部', 'sort_order' => 2],
            ['name' => '行政部', 'sort_order' => 3],
            ['name' => '營運部', 'sort_order' => 4],
            ['name' => '行銷部', 'sort_order' => 5],
        ];

        foreach ($departments as $department) {
            Department::updateOrCreate(
                ['name' => $department['name']],
                ['sort_order' => $department['sort_order']]
            );
        }
    }
}
