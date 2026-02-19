<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\Schedule;
use App\Models\ScheduleHoliday;
use App\Models\ScheduleRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ScheduleController extends Controller
{
    /**
     * 取得或建立指定年月的班表
     */
    public function show(Request $request, int $year, int $month): JsonResponse
    {
        $schedule = Schedule::firstOrCreate(
            ['year' => $year, 'month' => $month],
            ['is_confirmed' => false]
        );

        // 載入公休日
        $schedule->load('holidays');

        // 載入所有員工和他們的班表記錄（含有紀錄的離職員工）
        $employees = $this->getEmployeesForSchedule($schedule);

        return response()->json([
            'success' => true,
            'schedule' => $schedule,
            'employees' => $employees,
            'holidays' => $schedule->holidays->pluck('day')->toArray(),
        ]);
    }

    /**
     * 更新班表記錄（切換休假狀態）
     */
    public function updateRecord(Request $request): JsonResponse
    {
        $request->validate([
            'schedule_id' => 'required|exists:schedules,id',
            'employee_id' => 'required|exists:employees,id',
            'day' => 'required|integer|min:1|max:31',
            'force_action' => 'nullable|in:add,remove',
            'leave_type' => [
                'nullable',
                'string',
                'max:20',
                function ($attribute, $value, $fail) {
                    // 結合內建假別 + 啟用的自訂假別
                    $allowedTypes = array_merge(
                        ['personal', 'sick', 'hourly', 'annual'],
                        \App\Models\LeaveType::where('is_active', true)
                            ->pluck('code')
                            ->toArray()
                    );

                    if (!in_array($value, $allowedTypes)) {
                        $fail('無效的假別類型');
                    }
                },
            ],
        ]);

        // 檢查員工是否已離職
        $employee = Employee::findOrFail($request->employee_id);
        if (!$employee->is_active) {
            return response()->json([
                'success' => false,
                'message' => '該員工已離職，無法編輯班表',
            ], 403);
        }

        $schedule = Schedule::findOrFail($request->schedule_id);

        // 檢查班表是否已確認（只有管理員可以編輯已確認的班表）
        if ($schedule->is_confirmed && !Session::has('admin_id')) {
            return response()->json([
                'success' => false,
                'message' => '班表已確認，只有管理員可以編輯',
            ], 403);
        }

        // 取得或建立記錄
        $record = ScheduleRecord::firstOrCreate(
            [
                'schedule_id' => $request->schedule_id,
                'employee_id' => $request->employee_id,
                'day' => $request->day,
            ],
            ['is_off' => false]
        );

        // 根據操作模式處理
        if ($request->has('force_action')) {
            // 拖曳模式：強制設定狀態
            $record->is_off = ($request->force_action === 'add');

            if ($record->is_off && $request->has('leave_type')) {
                // 拖曳 + 假別模式：設定假別
                $record->leave_type = $request->leave_type;
            } elseif (!$record->is_off) {
                // 移除休假時清除假別
                $record->leave_type = null;
            }

            $record->save();
        } elseif ($request->has('leave_type')) {
            // 假別點擊模式：切換假別
            if ($record->is_off && $record->leave_type === $request->leave_type) {
                $record->is_off = false;
                $record->leave_type = null;
            } else {
                $record->is_off = true;
                $record->leave_type = $request->leave_type;
            }
            $record->save();
        } else {
            // 一般點擊模式：切換休假狀態
            if ($record->is_off) {
                $record->leave_type = null;
            }
            $record->toggleOff();
        }

        // 記錄操作日誌
        $adminId = Session::get('admin_id');
        ActivityLog::record(
            ActivityLog::ACTION_SCHEDULE_UPDATED,
            $adminId ? ActivityLog::USER_TYPE_ADMIN : ActivityLog::USER_TYPE_GUEST,
            $adminId,
            $request->employee_id,
            $request->schedule_id,
            [
                'day' => $request->day,
                'is_off' => $record->is_off,
            ]
        );

        return response()->json([
            'success' => true,
            'record' => $record,
        ]);
    }

    /**
     * 批次更新班表記錄（多選員工 × 多天）
     */
    public function batchUpdateRecords(Request $request): JsonResponse
    {
        $request->validate([
            'schedule_id' => 'required|exists:schedules,id',
            'employee_ids' => 'required|array|min:1',
            'employee_ids.*' => 'exists:employees,id',
            'days' => 'required|array|min:1',
            'days.*' => 'integer|min:1|max:31',
            'force_action' => 'nullable|in:add,remove',
            'leave_type' => [
                'nullable',
                'string',
                'max:20',
                function ($attribute, $value, $fail) {
                    $allowedTypes = array_merge(
                        ['personal', 'sick', 'hourly', 'annual'],
                        \App\Models\LeaveType::where('is_active', true)
                            ->pluck('code')
                            ->toArray()
                    );
                    if (!in_array($value, $allowedTypes)) {
                        $fail('無效的假別類型');
                    }
                },
            ],
        ]);

        $schedule = Schedule::findOrFail($request->schedule_id);

        // 檢查班表是否已確認（只有管理員可以編輯已確認的班表）
        if ($schedule->is_confirmed && !Session::has('admin_id')) {
            return response()->json([
                'success' => false,
                'message' => '班表已確認，只有管理員可以編輯',
            ], 403);
        }

        // 篩選在職員工
        $employees = Employee::whereIn('id', $request->employee_ids)
            ->where('is_active', true)
            ->get();

        if ($employees->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => '沒有有效的在職員工',
            ], 400);
        }

        $records = [];

        DB::transaction(function () use ($request, $schedule, $employees, &$records) {
            foreach ($employees as $employee) {
                foreach ($request->days as $day) {
                    $record = ScheduleRecord::firstOrCreate(
                        [
                            'schedule_id' => $schedule->id,
                            'employee_id' => $employee->id,
                            'day' => $day,
                        ],
                        ['is_off' => false]
                    );

                    if ($request->has('force_action')) {
                        $record->is_off = ($request->force_action === 'add');
                        if ($record->is_off && $request->has('leave_type')) {
                            $record->leave_type = $request->leave_type;
                        } elseif (!$record->is_off) {
                            $record->leave_type = null;
                        }
                        $record->save();
                    } elseif ($request->has('leave_type')) {
                        if ($record->is_off && $record->leave_type === $request->leave_type) {
                            $record->is_off = false;
                            $record->leave_type = null;
                        } else {
                            $record->is_off = true;
                            $record->leave_type = $request->leave_type;
                        }
                        $record->save();
                    } else {
                        if ($record->is_off) {
                            $record->leave_type = null;
                        }
                        $record->toggleOff();
                    }

                    $records[] = $record->toArray();
                }
            }
        });

        // 記錄操作日誌
        $adminId = Session::get('admin_id');
        ActivityLog::record(
            ActivityLog::ACTION_SCHEDULE_UPDATED,
            $adminId ? ActivityLog::USER_TYPE_ADMIN : ActivityLog::USER_TYPE_GUEST,
            $adminId,
            null,
            $request->schedule_id,
            [
                'batch' => true,
                'employee_ids' => $employees->pluck('id')->toArray(),
                'days' => $request->days,
                'force_action' => $request->force_action,
            ]
        );

        return response()->json([
            'success' => true,
            'records' => $records,
        ]);
    }

    /**
     * 確認班表（管理員專用）
     */
    public function confirm(Request $request, Schedule $schedule): JsonResponse
    {
        $adminId = Session::get('admin_id');

        if (!$adminId) {
            return response()->json([
                'success' => false,
                'message' => '需要管理員權限',
            ], 403);
        }

        if ($schedule->is_confirmed) {
            return response()->json([
                'success' => false,
                'message' => '班表已經確認過了',
            ], 400);
        }

        $schedule->confirm($adminId);

        // 記錄操作日誌
        ActivityLog::record(
            ActivityLog::ACTION_SCHEDULE_CONFIRMED,
            ActivityLog::USER_TYPE_ADMIN,
            $adminId,
            null,
            $schedule->id,
            [
                'year' => $schedule->year,
                'month' => $schedule->month,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => '班表已確認',
            'schedule' => $schedule,
        ]);
    }

    /**
     * 取消確認班表（管理員專用）
     */
    public function unconfirm(Request $request, Schedule $schedule): JsonResponse
    {
        $adminId = Session::get('admin_id');

        if (!$adminId) {
            return response()->json([
                'success' => false,
                'message' => '需要管理員權限',
            ], 403);
        }

        if (!$schedule->is_confirmed) {
            return response()->json([
                'success' => false,
                'message' => '班表尚未確認，無需取消',
            ], 400);
        }

        $schedule->unconfirm();

        // 記錄操作日誌
        ActivityLog::record(
            ActivityLog::ACTION_SCHEDULE_UNCONFIRMED,
            ActivityLog::USER_TYPE_ADMIN,
            $adminId,
            null,
            $schedule->id,
            [
                'year' => $schedule->year,
                'month' => $schedule->month,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => '班表確認已取消',
            'schedule' => $schedule,
        ]);
    }

    /**
     * 匯出班表為 Excel（管理員專用）
     */
    public function export(Request $request, int $year, int $month)
    {
        $adminId = Session::get('admin_id');

        if (!$adminId) {
            return response()->json([
                'success' => false,
                'message' => '需要管理員權限',
            ], 403);
        }

        $schedule = Schedule::where('year', $year)
            ->where('month', $month)
            ->first();

        if (!$schedule) {
            return response()->json([
                'success' => false,
                'message' => '找不到該月份的班表',
            ], 404);
        }

        // 記錄操作日誌
        ActivityLog::record(
            ActivityLog::ACTION_SCHEDULE_EXPORTED,
            ActivityLog::USER_TYPE_ADMIN,
            $adminId,
            null,
            $schedule->id,
            [
                'year' => $year,
                'month' => $month,
            ]
        );

        // 建立 Excel
        $spreadsheet = $this->createExcelSchedule($schedule, $year, $month);

        // 輸出檔案
        $writer = new Xlsx($spreadsheet);
        $filename = "班表_{$year}年{$month}月.xlsx";

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header("Content-Disposition: attachment;filename=\"{$filename}\"");
        header('Cache-Control: max-age=0');

        $writer->save('php://output');
        exit;
    }

    /**
     * 建立 Excel 班表
     */
    private function createExcelSchedule(Schedule $schedule, int $year, int $month): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        // 計算該月份的天數
        $daysInMonth = cal_days_in_month(CAL_GREGORIAN, $month, $year + 1911); // 轉換為西元年

        // A1: 年月標題
        $sheet->setCellValue('A1', "{$year}.{$month}");

        // A2: 空白
        $sheet->setCellValue('A2', '');

        // 設定日期列 (B1, C1, D1...)
        for ($day = 1; $day <= $daysInMonth; $day++) {
            $col = chr(66 + $day - 1); // B=66
            if ($day > 26) {
                $col = 'A' . chr(65 + $day - 27);
            }

            // 日期
            $sheet->setCellValue("{$col}1", $day);

            // 星期
            $timestamp = mktime(0, 0, 0, $month, $day, $year + 1911);
            $dayOfWeek = ['日', '一', '二', '三', '四', '五', '六'][date('w', $timestamp)];
            $sheet->setCellValue("{$col}2", $dayOfWeek);

            // 星期日塗橘色（店休）
            if ($dayOfWeek === '日') {
                for ($row = 2; $row <= 100; $row++) {
                    $sheet->getStyle("{$col}{$row}")->getFill()
                        ->setFillType(Fill::FILL_SOLID)
                        ->getStartColor()->setARGB('FFFFA500');
                }
            }
        }

        // 載入員工資料（含有紀錄的離職員工）
        $allEmployees = $this->getEmployeesForSchedule($schedule);
        // 攤平分組結果為一維集合，保留排序
        $employees = $allEmployees->flatten();

        $currentRow = 3;
        $currentDeptId = null;

        foreach ($employees as $employee) {
            // 如果換部門，先插入部門名稱
            if ($currentDeptId !== $employee->department_id) {
                $sheet->setCellValue("A{$currentRow}", $employee->department->name);
                $currentRow++;
                $currentDeptId = $employee->department_id;
            }

            // 員工名稱（離職員工標記）
            $displayName = $employee->is_active ? $employee->name : $employee->name . ' (已離職)';
            $sheet->setCellValue("A{$currentRow}", $displayName);

            // 填入休假日
            $offDays = $employee->scheduleRecords->where('is_off', true)->pluck('day')->toArray();
            for ($day = 1; $day <= $daysInMonth; $day++) {
                $col = chr(66 + $day - 1);
                if ($day > 26) {
                    $col = 'A' . chr(65 + $day - 27);
                }

                if (in_array($day, $offDays)) {
                    $sheet->getStyle("{$col}{$currentRow}")->getFill()
                        ->setFillType(Fill::FILL_SOLID)
                        ->getStartColor()->setARGB('FFFF0000'); // 紅色
                }
            }

            $currentRow++;
        }

        return $spreadsheet;
    }

    /**
     * 取得班表對應的所有員工（含該月在職的離職員工）
     */
    private function getEmployeesForSchedule(Schedule $schedule): Collection
    {
        $eagerLoad = ['department', 'scheduleRecords' => function ($query) use ($schedule) {
            $query->where('schedule_id', $schedule->id);
        }];

        // 在職員工：全部顯示
        $activeEmployees = Employee::where('is_active', true)
            ->with($eagerLoad)
            ->get();

        // 離職員工：該月份仍在職者（deactivated_at >= 該月1號）
        $westernYear = $schedule->year + 1911;
        $monthStart = sprintf('%04d-%02d-01', $westernYear, $schedule->month);

        $inactiveInMonth = Employee::where('is_active', false)
            ->where('deactivated_at', '>=', $monthStart)
            ->with($eagerLoad)
            ->get();

        // 合併後依部門分組，離職員工排在部門末尾
        return $activeEmployees->concat($inactiveInMonth)
            ->sortBy([
                ['department_id', 'asc'],
                ['is_active', 'desc'],  // 在職優先
                ['sort_order', 'asc'],
            ])
            ->groupBy('department_id');
    }

    /**
     * 切換公休日標記（管理員專用）
     */
    public function toggleHoliday(Request $request): JsonResponse
    {
        // 驗證請求
        $validated = $request->validate([
            'schedule_id' => 'required|exists:schedules,id',
            'day' => 'required|integer|min:1|max:31',
            'name' => 'nullable|string|max:100',
        ]);

        // 權限檢查：僅管理員可操作
        if (!session()->has('admin_id')) {
            return response()->json([
                'success' => false,
                'message' => '需要管理員權限'
            ], 403);
        }

        $schedule = Schedule::findOrFail($validated['schedule_id']);

        // 檢查日期是否為週日
        $westernYear = $schedule->year + 1911;
        $date = new \DateTime("{$westernYear}-{$schedule->month}-{$validated['day']}");
        $dayOfWeek = (int)$date->format('w'); // 0=Sunday

        if ($dayOfWeek === 0) {
            return response()->json([
                'success' => false,
                'message' => '週日已預設為公休日，無需額外標記'
            ], 400);
        }

        // 檢查是否已存在
        $holiday = ScheduleHoliday::where('schedule_id', $schedule->id)
            ->where('day', $validated['day'])
            ->first();

        if ($holiday) {
            // 取消標記
            $holiday->delete();

            // 記錄操作日誌
            ActivityLog::record(
                'holiday_removed',
                'admin',
                session('admin_id'),
                null,
                $schedule->id,
                ['day' => $validated['day']]
            );

            return response()->json([
                'success' => true,
                'action' => 'removed',
                'message' => '已取消公休日標記'
            ]);
        } else {
            // 新增標記
            $holiday = ScheduleHoliday::create([
                'schedule_id' => $schedule->id,
                'day' => $validated['day'],
                'name' => $validated['name'] ?? null,
            ]);

            // 記錄操作日誌
            ActivityLog::record(
                'holiday_added',
                'admin',
                session('admin_id'),
                null,
                $schedule->id,
                ['day' => $validated['day'], 'name' => $validated['name']]
            );

            return response()->json([
                'success' => true,
                'action' => 'added',
                'holiday' => $holiday,
                'message' => '已標記為公休日'
            ]);
        }
    }

    /**
     * 取得指定年月的公休日列表
     */
    public function getHolidays(int $year, int $month): JsonResponse
    {
        $schedule = Schedule::where('year', $year)
            ->where('month', $month)
            ->first();

        if (!$schedule) {
            return response()->json([
                'holidays' => []
            ]);
        }

        $holidays = ScheduleHoliday::where('schedule_id', $schedule->id)
            ->orderBy('day')
            ->get();

        return response()->json([
            'holidays' => $holidays
        ]);
    }
}
