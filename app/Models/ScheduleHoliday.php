<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ScheduleHoliday extends Model
{
    use HasFactory;

    protected $fillable = ['schedule_id', 'day', 'name'];

    /**
     * Get the schedule that owns the holiday.
     */
    public function schedule()
    {
        return $this->belongsTo(Schedule::class);
    }
}
