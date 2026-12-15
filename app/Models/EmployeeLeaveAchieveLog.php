<?php

namespace App\Models;

use App\Traits\CommonRelationships;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EmployeeLeaveAchieveLog extends Model
{
    protected $table = 'employee_leave_achieve_log';
    public $timestamps = false;
    protected $guarded = [];
    use CommonRelationships;
    protected $relationModel = \App\Models\EmployeeLeaveAchieveLog::class;

    /**
     * Called before the given attendance rows are deleted and rebuilt.
     * Open days (destination 0, not held for encashment) are taken back from their balance row and deleted;
     * processing grants them again if the duty still qualifies.
     * Used days (taken as leave, held for or paid by encashment) are kept, detached from the attendance row
     * that is about to go (earned_date keeps the date), so their history and balance stay as they are.
     */
    public static function releaseForAttendance($attendanceIds): void
    {
        $open = fn () => static::whereIn('employee_attendance_id', $attendanceIds)
            ->where('leave_final_destination', 0)
            ->whereNull('employee_encashment_log_id');

        $grants = $open()->whereNull('deleted_at')
            ->selectRaw('SUM(leave_count) as leave_count, employee_leave_balance_id')
            ->groupBy('employee_leave_balance_id')
            ->get();
        foreach ($grants as $item) {
            EmployeeLeaveBalance::where('id', $item->employee_leave_balance_id)
                ->whereNull('deleted_at')
                ->decrement('current_balance', $item->leave_count, ['achived_this_year' => DB::raw('achived_this_year - ' . (float) $item->leave_count)]); // undo the grant: both columns
        }
        $open()->delete();

        $used = static::whereIn('employee_attendance_id', $attendanceIds)->get(['id', 'employee_user_id', 'earned_date', 'leave_final_destination', 'employee_encashment_log_id']);
        if ($used->isNotEmpty()) {
            Log::warning('CPL day already used, kept while its attendance is rebuilt: check the duty still qualifies', $used->toArray());
            static::whereIn('id', $used->pluck('id'))->update(['employee_attendance_id' => null]);
        }
    }
}
