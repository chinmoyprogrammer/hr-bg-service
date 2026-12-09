<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class EmployeeOfficialInformation extends Model
{
    protected $table = 'employee_official_information';
    protected $fillable = [
        'id',
        'employee_user_id',
        'company_id',
        'branch_id',
        'department_id',
        'section_id',
        'sub_section_id',
        'designation_level_id',
        'designation_id',
        'employee_type',
        'joining_date',
        'provisioner_days',
        'confirmation_date',
        'observation_start_date',
        'observation_end_date',
        'observation_days',
        'reporting_supervisor_user_id',
        'gross_salary',
        'ait_eligible',
        'salary_payment_mode',
        'cash_pay_amount',
        'bank_pay_amount',
        'mobile_pay_amount',
        'bank_name_id',
        'branch_name_id',
        'bank_account_no',
        'mobile_banking_type',
        'payment_mobile_number',
        'facilities',
        'is_mealable',
        'is_free_meal',
        'meal_effective_date',
        'pay_period_basis',
        'employee_pf_employer_contribution_balance',
        'employee_pf_balance',
        'employee_pf_policy_id',
        'employee_ot_policy_id',
        'allotted_mobile_balance',
        'child_data_identifier_key_incoming',
        'leave_policy_id',
        'status',
        'is_draft',
        'created_user_id',
        'created_at',
        'updated_at',
        'updated_user_id',
        'deleted_by',
        'deleted_at',
        'shift_id'
    ];

    public $timestamps = false;


    public function employeeAttendanceTemps()
    {
        return $this->hasMany(EmployeeAttendanceTemp::class,'emp_code','emp_code_old');
    }

    public function employeeAttendancePunchHistories()
    {
        return $this->hasMany(EmployeeAttendancePunchHistory::class, 'emp_code', 'emp_code_old');
    }

    public function employeeOtPolicy()
    {
        return $this->hasOne(EmployeeOtPolicy::class, 'id', 'employee_ot_policy_id');
    }

    public function employeePfPolicy()
    {
        return $this->hasOne(EmployeePfPolicy::class, 'id', 'employee_pf_policy_id');
    }

    public function hasWeekendDays()
    {
        return $this->hasMany(EmployeeWeekendDays::class, 'employee_user_id', 'employee_user_id');
    }

    public function hasLeavePolicy()
    {
        return $this->hasOne(LeavePolicy::class, 'id', 'leave_policy_id');
    }

    public function hasLeavePolicyDetail()
    {
        return $this->hasMany(LeavePolicyDetail::class, 'leave_policy_id', 'leave_policy_id');
    }

    //.... late deduction policy
    public function hasLateDeductionPolicy()
    {
        return $this->hasOne(LateDeductionPolicy::class, 'id', 'late_deduction_policy_id');
    }

    //.... count late days till the date
    /**
     * Count late days for the employee in the last 35 days
     *
     * @return int
     */
    // public function lateDays()
    // {
    //     return DB::table('employee_attendance_status_logs')
    //         ->where('employee_user_id', $this->employee_user_id)
    //         // ->whereBetween('attendance_date',
    //         //                 [ date('Y-m-d', strtotime('-35 days')), date('Y-m-d')]
    //         //             )
    //         // ->where('attendance_status', 2)->get()
    //         ;
    // }

    public function lateDays(){
        return $this->hasMany(EmployeeAttendanceStatusLog::class, 'employee_user_id', 'employee_user_id');
    }


    public function attendanceLogs()
    {
        //EmployeeOfficialInformation.employee_user_id = employee_attendance_status_logs . employee_user_id
        //where attendance_status = 0
        //count()
        return $this->hasMany(EmployeeAttendanceStatusLog::class, 'employee_user_id', 'employee_user_id');
    }

    // has late_attendance_records // this is basically for "deductable" late attendance records
    public function hasLateAttendanceRecords()
    {
        return $this->hasMany(LateAttendanceRecord::class, 'employee_user_id', 'employee_user_id');
    }

    // has salary stracture
    public function hasSalaryStructure()
    {
        return $this->hasMany(PayrollSalaryHead::class, 'employee_user_id', 'employee_user_id');
    }


    // has prProblemRegisterAccoused Person
    public function hasPrProblemRegisterAccousedPerson()
    {
        return $this->hasMany(PrProblemRegisterAccousedPerson::class, 'user_id', 'employee_user_id');
    }

    //has OT data
    public function hasOTData()
    {
        return $this->hasMany(EmployeeOtData::class, 'employee_user_id', 'employee_user_id');
    }

    //has pf pf contribution
    public function hasPfContribution()
    {
        return $this->hasOne(EmployeePfContribution::class, 'employee_user_id', 'employee_user_id');
    }

    public function employeeAttendance()
    {
        return $this->hasMany(EmployeeAttendance::class, 'employee_user_id', 'employee_user_id');
    }

    //employee has early_out_requests
    public function hasEarlyOutRequests()
    {
        return $this->hasMany(EarlyOutRequest::class, 'employee_user_id', 'employee_user_id');
    }

     //has meal loan ait pf etc pauses
    public function hasMealLoanAitPfEtcPauses()
    {
        return $this->hasMany(MealLoanAitPfEtcPause::class, 'employee_user_id', 'employee_user_id');
    }

    // approved "after checkout" separation not yet applied (user still active); AttendanceProcessingService deactivates on its effective date
    public function pendingAfterCheckoutSeparation()
    {
        return $this->hasOne(SeparationApplication::class, 'employee_user_id', 'employee_user_id')
            ->where('action_type', 'after_checkout')
            ->where('status', 'Approved')
            ->where('employee_status_updated', 0)
            ->orderBy('effective_date');
    }

    public function hasRosterAssignment()
    {
        return $this->hasMany(RosterAssignment::class, 'employee_user_id', 'employee_user_id');
    }


    // has non weekend holidays
    public function hasNonWeekendHolidays()
    {
        return $this->hasMany(Holiday::class, 'employee_user_id', 'employee_user_id')
        ->where('holiday_type_id', '<>', 8)
        ;
    }

    // has payroll_pre_salary_sheet_deductions
    public function hasPayrollPreSalarySheetDeductions()
    {
        return $this->hasMany(PayrollPreSalarySheetDeduction::class, 'employee_user_id', 'employee_user_id');
    }

    //... has unpaid leave
    public function hasUnpaidLeave()
    {
        return $this->hasMany(LeaveApplicationDetail::class, 'employee_user_id', 'employee_user_id')
        ->where('leave_head_id', 6)
        ;
    }

    // has late_attendance_consideration_requests
    public function hasLateAttendanceConsiderationRequests()
    {
        return $this->hasMany(LateAttendanceConsiderationRequest::class, 'employee_user_id', 'employee_user_id');
    }

    /**
     * Employees who can get attendance on/after $fromDate: active users, plus inactive users whose
     * approved separation takes effect on/after it (the effective date is the last working day).
     * Pair with lastWorkingDays() to stop each inactive employee at that date.
     */
    public function scopeEmployedFrom($query, string $fromDate)
    {
        return $query->where(function ($q) use ($fromDate) {
            $q->whereExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('users')
                    ->whereColumn('users.id', 'employee_official_information.employee_user_id')
                    ->where('users.status', 1);
            })->orWhereExists(function ($q) use ($fromDate) {
                $q->select(DB::raw(1))
                    ->from('separation_applications')
                    ->whereColumn('separation_applications.employee_user_id', 'employee_official_information.employee_user_id')
                    ->where('separation_applications.approval_status', 1)
                    ->whereNull('separation_applications.deleted_at')
                    ->where('separation_applications.effective_date', '>=', $fromDate);
            });
        });
    }

    /**
     * Last working day (approved separation effective date) of each INACTIVE employee among $userIds:
     * [employee_user_id => 'Y-m-d']. An inactive employee missing here has no separation and gets no attendance.
     */
    public static function lastWorkingDays($userIds): array
    {
        $inactive = DB::table('users')->whereIn('id', $userIds)->where('status', '<>', 1)->pluck('id');

        $lastDays = DB::table('separation_applications')
            ->whereIn('employee_user_id', $inactive)
            ->where('approval_status', 1)
            ->whereNull('deleted_at')
            ->groupBy('employee_user_id')
            ->selectRaw('employee_user_id, MIN(effective_date) AS effective_date')
            ->pluck('effective_date', 'employee_user_id')
            ->all();

        return $inactive->mapWithKeys(fn ($id) => [$id => $lastDays[$id] ?? null])->all();
    }

    public const ORG_FIELDS = ['branch_id', 'department_id', 'section_id', 'sub_section_id'];

    /**
     * Org history (employee_org_histories, owned by hr-admin-backend) of $userIds up to $toDate:
     * [employee_user_id => [[effective_from, org], ...]] oldest first. Read with orgOn().
     */
    public static function orgHistories($userIds, string $toDate): array
    {
        $histories = [];
        DB::table('employee_org_histories')
            ->whereIn('employee_user_id', $userIds)
            ->where('effective_from', '<=', $toDate)
            ->orderBy('effective_from')->orderBy('id')
            ->get(array_merge(['employee_user_id', 'effective_from'], self::ORG_FIELDS))
            ->each(function ($h) use (&$histories) {
                $histories[$h->employee_user_id][] = [$h->effective_from, array_intersect_key((array) $h, array_flip(self::ORG_FIELDS))];
            });

        return $histories;
    }

    /** the org this employee had on $date from orgHistories(), or null when no history row covers it */
    public static function orgOn(array $histories, int $userId, string $date): ?array
    {
        $org = null;
        foreach ($histories[$userId] ?? [] as [$from, $rowOrg]) {
            if ($from > $date) break;
            $org = $rowOrg;
        }
        return $org;
    }

    /** false when an inactive employee is past (or has no) last working day; $lastWorkingDays from lastWorkingDays() */
    public static function employedOn(int $userId, string $date, array $lastWorkingDays): bool
    {
        if (!array_key_exists($userId, $lastWorkingDays)) return true; // active
        $lastDay = $lastWorkingDays[$userId];
        return $lastDay !== null && $date <= $lastDay;
    }


}

