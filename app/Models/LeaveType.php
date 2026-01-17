<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LeaveType extends Model
{
    use HasFactory;

    protected $fillable = ['code', 'name', 'is_active', 'sort_order'];

    protected $casts = ['is_active' => 'boolean'];

    // 內建假別類型（不可刪除）
    const BUILT_IN_TYPES = ['personal', 'sick', 'hourly', 'annual'];

    // 自訂假別上限
    const MAX_CUSTOM_TYPES = 5;

    // 自訂假別統一顏色
    const CUSTOM_COLOR = '#F97316'; // Orange-500

    /**
     * 生成下一個可用的 custom code
     */
    public static function generateNextCode(): string
    {
        $existingCodes = self::pluck('code')->toArray();

        for ($i = 1; $i <= self::MAX_CUSTOM_TYPES; $i++) {
            $code = "custom_{$i}";
            if (!in_array($code, $existingCodes)) {
                return $code;
            }
        }

        throw new \Exception('已達到自定義假別上限（5個）');
    }

    /**
     * 檢查是否還能新增更多自訂假別
     */
    public static function canAddMore(): bool
    {
        return self::where('is_active', true)->count() < self::MAX_CUSTOM_TYPES;
    }

    /**
     * 取得所有啟用的自訂假別（按排序）
     */
    public static function getActive()
    {
        return self::where('is_active', true)
            ->orderBy('sort_order')
            ->get();
    }
}
