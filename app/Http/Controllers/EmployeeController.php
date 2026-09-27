<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Department;
use App\Models\Employee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmployeeController extends Controller
{
    /**
     * 取得所有員工（按部門分組）
     */
    public function index(): JsonResponse
    {
        $departments = Department::with(['employees' => function ($query) {
            $query->where('is_active', true)->orderBy('sort_order');
        }])->orderBy('sort_order')->get();

        return response()->json([
            'success' => true,
            'departments' => $departments,
        ]);
    }

    /**
     * 記錄員工被選擇
     */
    public function select(Request $request, Employee $employee): JsonResponse
    {
        $request->validate([
            'schedule_id' => 'nullable|exists:schedules,id',
        ]);

        // 記錄選擇員工的日誌
        ActivityLog::record(
            ActivityLog::ACTION_EMPLOYEE_SELECTED,
            ActivityLog::USER_TYPE_GUEST,
            null,
            $employee->id,
            $request->schedule_id,
            [
                'employee_name' => $employee->name,
                'employee_color' => $employee->color,
            ]
        );

        return response()->json([
            'success' => true,
            'employee' => $employee,
        ]);
    }

    /**
     * 取得可用的員工代表色
     */
    public function getAvailableColors(Request $request): JsonResponse
    {
        if (! session()->has('admin_id')) {
            return $this->adminRequiredResponse();
        }

        $validated = $request->validate([
            'employee_id' => 'nullable|integer|exists:employees,id',
        ]);

        $allColors = config('employee_colors');
        $usedColors = Employee::query()
            ->when(
                isset($validated['employee_id']),
                fn ($query) => $query->where('id', '!=', $validated['employee_id'])
            )
            ->pluck('color')
            ->toArray();

        $availableColors = array_filter($allColors, function ($color) use ($usedColors) {
            return ! in_array($color['hex'], $usedColors, true);
        });

        return response()->json([
            'success' => true,
            'colors' => array_values($availableColors),
        ]);
    }

    /**
     * 新增員工
     */
    public function store(Request $request): JsonResponse
    {
        if (! session()->has('admin_id')) {
            return $this->adminRequiredResponse();
        }

        $validated = $request->validate([
            'name' => 'required|string|max:50',
            'department_id' => 'required|exists:departments,id',
            'color' => 'required|regex:/^#[0-9A-F]{6}$/i',
            'branch' => 'required|in:一館,二館,三館,四館',
        ]);

        // 驗證顏色未被使用
        if (Employee::where('color', $validated['color'])->exists()) {
            return response()->json([
                'success' => false,
                'message' => '此顏色已被使用，請選擇其他顏色',
            ], 400);
        }

        // 取得該部門最大 sort_order
        $maxSortOrder = Employee::where('department_id', $validated['department_id'])
            ->max('sort_order');

        $employee = Employee::create([
            'name' => $validated['name'],
            'department_id' => $validated['department_id'],
            'color' => $validated['color'],
            'branch' => $validated['branch'],
            'sort_order' => ($maxSortOrder ?? 0) + 1,
            'is_active' => true,
        ]);

        // 記錄操作日誌
        ActivityLog::record(
            'employee_created',
            ActivityLog::USER_TYPE_ADMIN,
            session('admin_id'),
            $employee->id,
            null,
            [
                'employee_name' => $employee->name,
                'department_id' => $employee->department_id,
                'color' => $employee->color,
                'branch' => $employee->branch,
            ]
        );

        return response()->json([
            'success' => true,
            'employee' => $employee->load('department'),
        ]);
    }

    /**
     * 編輯員工資料（管理員專用）
     */
    public function update(Request $request, Employee $employee): JsonResponse
    {
        if (! session()->has('admin_id')) {
            return $this->adminRequiredResponse();
        }

        if (! $employee->is_active) {
            return response()->json([
                'success' => false,
                'message' => '離職員工無法編輯',
            ], 400);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:50',
            'department_id' => 'required|exists:departments,id',
            'color' => 'required|regex:/^#[0-9A-F]{6}$/i',
            'branch' => 'required|in:一館,二館,三館,四館',
        ]);

        if (Employee::where('color', $validated['color'])
            ->where('id', '!=', $employee->id)
            ->exists()) {
            return response()->json([
                'success' => false,
                'message' => '此顏色已被使用，請選擇其他顏色',
            ], 400);
        }

        $before = $employee->only(['name', 'department_id', 'color', 'branch']);

        DB::transaction(function () use ($employee, $validated) {
            if ($employee->department_id !== (int) $validated['department_id']) {
                $validated['sort_order'] = (Employee::where('department_id', $validated['department_id'])
                    ->max('sort_order') ?? 0) + 1;
            }

            $employee->update($validated);
        });

        ActivityLog::record(
            ActivityLog::ACTION_EMPLOYEE_UPDATED,
            ActivityLog::USER_TYPE_ADMIN,
            session('admin_id'),
            $employee->id,
            null,
            [
                'before' => $before,
                'after' => $employee->only(['name', 'department_id', 'color', 'branch']),
            ]
        );

        return response()->json([
            'success' => true,
            'message' => '員工資料已更新',
            'employee' => $employee->load('department'),
        ]);
    }

    /**
     * 刪除員工（軟刪除）
     */
    public function destroy(Employee $employee): JsonResponse
    {
        if (! session()->has('admin_id')) {
            return $this->adminRequiredResponse();
        }

        // 軟刪除：將 is_active 設為 false，記錄離職日期
        $employee->is_active = false;
        $employee->deactivated_at = now()->toDateString();
        $employee->save();

        // 記錄操作日誌
        ActivityLog::record(
            'employee_deleted',
            ActivityLog::USER_TYPE_ADMIN,
            session('admin_id'),
            $employee->id,
            null,
            ['employee_name' => $employee->name]
        );

        return response()->json([
            'success' => true,
            'message' => '員工已刪除',
        ]);
    }

    private function adminRequiredResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => '需要管理員權限',
        ], 403);
    }
}
