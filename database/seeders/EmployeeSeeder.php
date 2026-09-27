<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\Employee;
use Illuminate\Database\Seeder;

class EmployeeSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $departments = Department::orderBy('sort_order')->take(5)->get();
        $employeesPerDepartment = 6;
        $totalEmployees = $departments->count() * $employeesPerDepartment;

        $colors = collect(config('employee_colors'))
            ->pluck('hex')
            ->unique()
            ->values();

        if ($colors->count() < $totalEmployees) {
            throw new \RuntimeException("employee_colors 不足，至少需要 {$totalEmployees} 種唯一顏色。");
        }

        $colorIndex = 0;
        $employeeNumber = 1;
        $branches = ['一館', '二館', '三館', '四館'];

        foreach ($departments as $department) {
            for ($sortOrder = 1; $sortOrder <= $employeesPerDepartment; $sortOrder++) {
                $employeeName = sprintf('員工%02d', $employeeNumber);

                Employee::updateOrCreate(
                    ['name' => $employeeName],
                    [
                        'department_id' => $department->id,
                        'branch' => $branches[($employeeNumber - 1) % count($branches)],
                        'color' => $colors[$colorIndex],
                        'is_active' => true,
                        'sort_order' => $sortOrder,
                    ]
                );

                $employeeNumber++;
                $colorIndex++;
            }
        }
    }
}
