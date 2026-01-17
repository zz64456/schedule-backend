<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\LeaveType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeaveTypeController extends Controller
{
    /**
     * 取得所有啟用的自訂假別
     */
    public function index(): JsonResponse
    {
        $leaveTypes = LeaveType::getActive();

        return response()->json([
            'success' => true,
            'leave_types' => $leaveTypes,
            'color' => LeaveType::CUSTOM_COLOR,
            'can_add_more' => LeaveType::canAddMore(),
        ]);
    }

    /**
     * 新增自訂假別（管理員專用）
     */
    public function store(Request $request): JsonResponse
    {
        // 權限檢查
        if (!session()->has('admin_id')) {
            return response()->json([
                'success' => false,
                'message' => '需要管理員權限',
            ], 403);
        }

        // 檢查數量限制
        if (!LeaveType::canAddMore()) {
            return response()->json([
                'success' => false,
                'message' => '已達到自定義假別上限（5個），無法新增更多',
            ], 400);
        }

        // 驗證輸入（單一中文字）
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'regex:/^[\x{4e00}-\x{9fa5}]$/u', // Unicode 中文字範圍
            ],
        ], [
            'name.regex' => '假別名稱必須為單一中文字',
        ]);

        // 檢查重複名稱
        if (LeaveType::where('name', $validated['name'])
            ->where('is_active', true)
            ->exists()) {
            return response()->json([
                'success' => false,
                'message' => '此假別名稱已存在',
            ], 400);
        }

        // 生成代碼
        try {
            $code = LeaveType::generateNextCode();
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }

        // 計算排序順序
        $maxSortOrder = LeaveType::max('sort_order') ?? 0;

        // 建立假別
        $leaveType = LeaveType::create([
            'code' => $code,
            'name' => $validated['name'],
            'is_active' => true,
            'sort_order' => $maxSortOrder + 1,
        ]);

        // 記錄操作日誌
        ActivityLog::record(
            'leave_type_created',
            ActivityLog::USER_TYPE_ADMIN,
            session('admin_id'),
            null,
            null,
            ['code' => $code, 'name' => $validated['name']]
        );

        return response()->json([
            'success' => true,
            'leave_type' => $leaveType,
            'message' => '自定義假別新增成功',
        ]);
    }

    /**
     * 刪除自訂假別（軟刪除 - 管理員專用）
     */
    public function destroy(LeaveType $leaveType): JsonResponse
    {
        // 權限檢查
        if (!session()->has('admin_id')) {
            return response()->json([
                'success' => false,
                'message' => '需要管理員權限',
            ], 403);
        }

        // 軟刪除
        $leaveType->is_active = false;
        $leaveType->save();

        // 記錄操作日誌
        ActivityLog::record(
            'leave_type_deleted',
            ActivityLog::USER_TYPE_ADMIN,
            session('admin_id'),
            null,
            null,
            ['code' => $leaveType->code, 'name' => $leaveType->name]
        );

        return response()->json([
            'success' => true,
            'message' => '自定義假別已刪除',
        ]);
    }
}
