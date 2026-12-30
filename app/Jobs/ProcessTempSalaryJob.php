<?php

namespace App\Jobs;

use App\Models\BusinessSetting;
use App\Models\EmployeeOfficialInformation;
use App\Models\EmployeeOtData;
use App\Models\LateAttendanceRecord;
use App\Models\MealLoanAitPfEtcPause;
use App\Models\PayrollPreSalarySheetDeduction;
use App\Models\PayrollSalaryAdvanceLoanNOtherInstallment;
use App\Models\PayrollSalaryAdvanceNLoan;
use App\Models\PayrollSalaryHead;
use App\Models\PrProblemRegisterAccousedPerson;
use App\Models\SalaryHead;
use App\Models\User;
use App\Support\RunTracker;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log;


class ProcessTempSalaryJob extends Job implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    protected array $payload;

    // seconds; overrides the worker's --timeout (salary for all employees runs long)
    public $timeout = 600;

    // salary head per loan type
    private const LOAN_HEADS = [
        'loan'    => 18, // Loan Installment(Long)
        'advance' => 20, // Loan Installment(Advance)
        'pf_loan' => 21, // Loan Installment(PF)
    ];

    // order loans are recovered in when net salary can't cover them all
    private const LOAN_PRIORITY = ['advance' => 1, 'loan' => 2, 'pf_loan' => 3];

    // salary_heads.head_category of others deduction heads (fuel etc.), owned by hr-admin PayrollOthersDeduction
    private const OTHERS_DEDUCTION_HEAD_CATEGORY = 2;
    // meal_loan_ait_pf_etc_pauses.pause_type of a monthly deduction pause (SERVICE_PAUSE_TYPE)
    private const OTHERS_DEDUCTION_PAUSE_TYPE = 6;
    // salary_heads.id of "previous Month Negative Salary" (open payroll_negative_salary_balances rows)
    private const NEGATIVE_CARRY_HEAD = 24;

    public function __construct(array $payload)
    {
        $this->payload = $payload;
        $this->connection = 'rabbitmq';
        $this->queue = 'processTempSalary_queue';
    }

    public function handle(): void
    {
        $payload = $this->payload;
        Log::info('Ki re vai!!!', ['payload' => $payload]);
        $PayrollSalarySheetTemp = [];
        $PayrollPreSalarySheetDeduction = [];
        $PayrollSalaryAdvanceLoanNOtherInstallment = [];
        $PayrollSalarySheetHeadsTemp = [];
        $EmployeePfContribution = [];
        $payrollAccruedAllowanceIncome = [];
        $PayrollAttendanceSummaryValues = [];
        $generateMonth = date('n', strtotime($payload['salary_calculate_month_year']));
        $generateYear  = date('Y', strtotime($payload['salary_calculate_month_year']));
        $meal_rate = BusinessSetting::where('settings_key', 'PER_MEAL_COST')->first()->value;

        // attendance summary of this month: [employee_user_id => [type => value]]
        $summaryByUser = DB::table('payroll_attendance_summary_values')
            ->where('year', (int) $generateYear)
            ->where('month', (int) $generateMonth)
            ->get(['employee_user_id', 'type', 'value'])
            ->groupBy('employee_user_id')
            ->map(fn ($rows) => $rows->pluck('value', 'type'));

        // unit (branch/department/section/sub-section) the summary filed each employee under this month;
        // rows saved before these columns existed have none -> employee_official_information below
        $unitByUser = DB::table('payroll_attendance_summary_values')
            ->where('year', (int) $generateYear)
            ->where('month', (int) $generateMonth)
            ->whereNotNull('branch_id')
            ->orderBy('id')
            ->get(['employee_user_id', 'branch_id', 'department_id', 'section_id', 'sub_section_id'])
            ->keyBy('employee_user_id');

        // employees whose meal count (type 28) HR typed on Attendance Summary Manual (fixed attendance);
        // every other count comes from hr-admin Meal Manage
        $manualMealUsers = DB::table('payroll_attendance_summary_values')
            ->where('year', (int) $generateYear)
            ->where('month', (int) $generateMonth)
            ->where('type', '28')
            ->where('generated_by', 'manual')
            ->pluck('employee_user_id')
            ->flip();

        // loan / pf_loan / advance installments due this month, grouped by employee.
        // Read from the repayment schedule (hr-admin LoanService owns it), so carried
        // amounts, reschedules, waivers and a smaller last installment are honoured.
        $dueLoanRowsByUser = $this->dueLoanRows((int) $generateMonth, (int) $generateYear, $payload['employeeIds'] ?? []);

        // others deductions (fuel etc.) to take this month, per employee: [head_id => amount]
        $othersDeductionsByUser = $this->othersDeductionRows((int) $generateMonth, (int) $generateYear, $payload['employeeIds'] ?? []);

        // negative salary carried from earlier final sheets: [employee_user_id => rows], taken in full
        $negativeCarryByUser = DB::table('payroll_negative_salary_balances')
            ->where('status', 0)
            ->whereRaw('year * 12 + month < ?', [(int) $generateYear * 12 + (int) $generateMonth])
            ->when(count($payload['employeeIds'] ?? []) > 0, fn ($q) => $q->whereIn('employee_user_id', $payload['employeeIds']))
            ->orderBy('year')->orderBy('month')
            ->get(['id', 'employee_user_id', 'amount'])
            ->groupBy('employee_user_id');

        // increment arrears HR chose to pay once in this salary (hr-admin IncrementService): a one-time earning,
        // not prorated, with no PF / AIT on it (both are fixed amounts here)
        $arrearHeadId = DB::table('salary_heads')->where('head_name', 'Increment Arrear')->whereNull('deleted_at')->value('id');
        $arrearsByUser = $arrearHeadId && Schema::hasColumn('increment_promotion_history', 'arrear_salary_month')
            ? DB::table('increment_promotion_history')->where('arrear_pay', 1)->where('arrear_months', '>', 0)->whereNotNull('applied_at')->whereNull('deleted_at')
                ->where('arrear_salary_month', sprintf('%04d-%02d-01', $generateYear, $generateMonth))
                ->when(count($payload['employeeIds'] ?? []) > 0, fn ($q) => $q->whereIn('employee_user_id', $payload['employeeIds']))
                ->get(['employee_user_id', 'increment_amount', 'arrear_months'])->groupBy('employee_user_id')
            : collect();

        // PR damages paused for this month -- only pauses linked to one PR count
        $pausedPrKeys = DB::table('meal_loan_ait_pf_etc_pauses')
            ->where('pause_type', 3) // 3 = pr installment deduction pause
            ->where('pause_month', (int) $generateMonth)
            ->where('pause_year', (int) $generateYear)
            ->where('approval_status', 1)
            ->whereNull('deleted_at')
            ->where('child_data_identifier_key_incoming', 'like', 'pr\_problem\_register\_accoused\_persons\_%')
            ->pluck('child_data_identifier_key_incoming')
            ->all();

        $userQuery = User::with(
            [
                'hasOfficialInformation' => function ($query) {
                    $query->whereNull('deleted_at')->whereNull('deleted_by');
                },
                'hasOfficialInformation.employeePfPolicy' => function ($query) {
                    $query->whereNull('deleted_at')->whereNull('deleted_by');
                },
                'hasOfficialInformation.hasPfContribution' => function ($query) use ($payload) {
                    $query->whereNull('deleted_at')
                        ->whereNull('deleted_by')
                        ->orderBy('effective_date', 'desc');
                },
                'hasOfficialInformation.attendanceLogs' => function ($query) use ($payload) {
                    $query->whereNull('employee_attendance_status_logs.deleted_at')
                        ->whereNull('employee_attendance_status_logs.deleted_by')
                        ->whereBetween('employee_attendance_status_logs.attendance_date',  [
                            date('Y-m-01', strtotime($payload['salary_calculate_month_year'])),
                            date('Y-m-t', strtotime($payload['salary_calculate_month_year']))
                        ])
                        ->whereHas('attendance', function ($query) use ($payload) {
                            $query->whereNull('deleted_at')
                                ->whereNull('deleted_by');
                        })
                        ->join('employee_attendance','employee_attendance_status_logs.employee_attendance_id','=','employee_attendance.id')
                        ;
                },
                'hasOfficialInformation.hasLateAttendanceRecords' => function ($query) use ($payload) { //// this is basically for "deductable" late attendance records
                    $query->whereNull('deleted_at')
                        ->whereNull('deleted_by')
                        ->where(
                            'month',
                            date('m', strtotime($payload['salary_calculate_month_year']))
                        )
                        ->where('year', date('Y', strtotime($payload['salary_calculate_month_year'])))
                        ->whereRaw('deduction_status != "Waived"');
                },
                'hasOfficialInformation.hasSalaryStructure' => function ($query) {
                    $query->whereNull('deleted_at')->whereNull('deleted_by');
                },
                'hasOfficialInformation.hasPrProblemRegisterAccousedPerson' => function ($query) {
                    // only PR damages that still have something to collect
                    $query->whereNull('deleted_at')
                        ->whereNull('deleted_by')
                        ->where('is_fully_paid', 0)
                        ->where('balance', '>', 0)
                        ->where('installment_amount', '>', 0)
                        ->whereHas('problemRegister', function ($query) {
                            $query->whereNull('deleted_at')
                                ->whereNull('deleted_by');
                        });
                },
                'hasOfficialInformation.hasLateDeductionPolicy' => function ($query) {
                    $query->whereNull('deleted_at')->whereNull('deleted_by');
                },
                'hasOfficialInformation.hasMealLoanAitPfEtcPauses' => function ($query) {
                    $query->whereNull('deleted_at')->whereNull('deleted_by');
                },
                'hasOfficialInformation.hasPayrollPreSalarySheetDeductions' => function ($query) use ($payload) {
                    $query->whereNull('deleted_at')
                    ->whereNull('deleted_by')
                    ->where('year', date('Y', strtotime($payload['salary_calculate_month_year'])))
                    ->where('month', date('m', strtotime($payload['salary_calculate_month_year'])))
                    ;
                },
                'hasOfficialInformation.hasUnpaidLeave' => function ($query) use ($payload) {
                    $query->whereNull('deleted_at')
                        ->whereNull('deleted_by')
                        ->whereBetween('leave_date',  [
                            date('Y-m-01', strtotime($payload['salary_calculate_month_year'])),
                            date('Y-m-t', strtotime($payload['salary_calculate_month_year']))
                        ])
                    ;
                },
                'hasOfficialInformation.hasLateAttendanceConsiderationRequests' => function ($query) use ($payload) {
                    $query->whereNull('deleted_at')
                    ->whereNull('deleted_by')
                    ->where('approval_status', 1) // only approved requests count
                    ->where('month', date('m', strtotime($payload['salary_calculate_month_year'])))
                    ->where('year', date('Y', strtotime($payload['salary_calculate_month_year'])))
                    ;
                    },
            ]
        )
            ->where('status', 1)
            ->where('user_type_id', 1) // 1 = employee
            ->where('is_draft', 0)
            ->whereNull('deleted_by')
            ->whereNull('deleted_at')
            // joined after this salary month = not on this month's sheet (no proration/attendance applies to them)
            ->whereHas('hasOfficialInformation', fn ($q) => $q->where(fn ($q) => $q
                ->whereNull('joining_date')
                ->orWhere('joining_date', '<=', date('Y-m-t', strtotime($payload['salary_calculate_month_year'])))));
        if (isset($payload['employeeIds']) && count($payload['employeeIds']) > 0) {
            $userQuery->whereIn('id', $payload['employeeIds']);
        }
        $rejoinGapsByUser = DB::table('rejoin_applications')->whereNotNull('activated_at')->whereNull('deleted_at')
            ->where('rejoin_date', '>', date('Y-m-01', strtotime($payload['salary_calculate_month_year'])))
            ->where('last_working_day', '<', date('Y-m-t', strtotime($payload['salary_calculate_month_year'])))
            ->get(['employee_user_id', 'last_working_day', 'rejoin_date'])->groupBy('employee_user_id');
        $userQuery->lazy()
            ->each(function ($user) use ($rejoinGapsByUser, &$PayrollPreSalarySheetDeduction, &$PayrollSalaryAdvanceLoanNOtherInstallment, &$PayrollSalarySheetHeadsTemp, $payload, &$EmployeePfContribution, &$PayrollSalarySheetTemp, &$PayrollAttendanceSummaryValues,$meal_rate, $summaryByUser, $manualMealUsers, $dueLoanRowsByUser, $pausedPrKeys, $othersDeductionsByUser, $negativeCarryByUser, $unitByUser) {
                $total_earning = $total_deductable = $net_salary_payable = 0;
                $generateMonth = date('n', strtotime($payload['salary_calculate_month_year']));
                $generateYear  = date('Y', strtotime($payload['salary_calculate_month_year']));

                $basicSalary = $user->hasOfficialInformation->hasSalaryStructure?->where('salary_head_id', 6)->first()?->amount ?? 0; // basic salary, 6 = basic head
                //Log::info("Basic Salary: ", ['basicSalary' => $basicSalary]);
                $gross_salary_of_1_day = $user->hasOfficialInformation->gross_salary / date('t', strtotime($payload['salary_calculate_month_year']));
                $basic_salary_of_1_day =  $basicSalary / date('t', strtotime($payload['salary_calculate_month_year']));


                //... calculate late deductions
                $total_present_days = $user->hasOfficialInformation->attendanceLogs?->where('attendance_status', 1)->count() ?? 0;
                //$deductable_late_days = $user->hasOfficialInformation->hasLateAttendanceRecords?->count() ?? 0; // this is basically for "deductable" late attendance records


                //... calculate payable days
                // a half-day unpaid leave (first_second_half 4 = 1st half, 6 = 2nd half) is half a day, not a full one
                $unpaidLeaveDeduction = $user->hasOfficialInformation->hasUnpaidLeave
                    ->sum(fn ($d) => in_array((int) $d->first_second_half, [4, 6]) ? 0.5 : 1);
                $late_deduction_policy = $user->hasOfficialInformation->hasLateDeductionPolicy;
                $late_attendance_consideration_requests = $user->hasOfficialInformation->hasLateAttendanceConsiderationRequests?->first()->consider_days ?? 0;
                $absentDays = $user->hasOfficialInformation->attendanceLogs?->whereIn('attendance_status', [0])->count() ?? 0; 
                // half-day statuses: 3/5 = half absent, 4/6 = approved half leave, 32/33 = half Special Leave
                $halfDayAbsentDays = 0; // punched days: the absent half is cut from the full Present day
                $halfLeaveNoPunch  = 0; // no-punch days: each approved half leave is a paid half day
                $halfAbsentNoPunch = 0; // no-punch days without status 0: absent half, for the summary only
                foreach ($user->hasOfficialInformation->attendanceLogs?->groupBy('attendance_date') ?? [] as $dayLogs) {
                    $st = $dayLogs->pluck('attendance_status')->map(fn ($s) => (int) $s);
                    $halfAbsent = $st->intersect([3, 5])->count();
                    if ($st->contains(1)) { $halfDayAbsentDays += $halfAbsent; continue; }
                    // 32 / 33 = SPL(FH) / SPL(SH), a paid half like an approved half leave (on punched days the 3 / 5 is simply gone)
                    $halfLeaveNoPunch += $st->intersect([4, 6, 32, 33])->count();
                    if (!$st->contains(0)) $halfAbsentNoPunch += $halfAbsent;
                }
                $weekendDays = $user->hasOfficialInformation->attendanceLogs?->whereIn('attendance_status', [17, 20])->count() ?? 0; 
                $holidayDays = $user->hasOfficialInformation->attendanceLogs?->whereIn('attendance_status', [9])->count() ?? 0; 
                // Special Leave (24) is paid like leave; it is kept in summary type '8', never as type '24' (that is payable days)
                $paidLeaveDays = $user->hasOfficialInformation->attendanceLogs?->whereIn('attendance_status', [8, 24])->count() ?? 0;
                $weekendDutyDays = $user->hasOfficialInformation->attendanceLogs?->whereIn('attendance_status', [20])->count() ?? 0;
                $leaveCompensetated = $user->hasOfficialInformation->attendanceLogs?->whereIn('attendance_status', [22])->count() ?? 0;

                $total_present_days = $total_present_days - $weekendDutyDays;

                //.... extract deductable late days, weekends, holidays, paid leave, absent days
                $late_days = $user->hasOfficialInformation->attendanceLogs?->where('attendance_status',2)->count() ?? 0;
                $deductable_late_days = (int) ($late_days / ($late_deduction_policy->max_late_days+1));
                // consider days only cancel a late deduction, never add days on top
                $net_deductable_late_days = max($deductable_late_days - $late_attendance_consideration_requests, 0);


                $payable_days = $total_present_days 
                                - $unpaidLeaveDeduction
                                // absent days are not in any added term, so they are left out by themselves -- no subtraction
                                - ($halfDayAbsentDays * 0.5)
                                + ($halfLeaveNoPunch * 0.5)
                                + $weekendDays
                                + $holidayDays
                                + $paidLeaveDays
                                // late is cut here as days (deductable - considered), not as a late head (15)
                                - $net_deductable_late_days
                                ;
                $payable_days = max($payable_days, 0);
                // payable days can never exceed the days in the month
                $payable_days = min($payable_days, (int) date('t', strtotime($payload['salary_calculate_month_year'])));

                $absentDays = $absentDays + (($halfDayAbsentDays + $halfAbsentNoPunch) * 0.5);

                // the saved attendance summary (hr-admin Payroll > Attendance Summary, incl. 'manual' rows)
                // overrides the log-based values above; summary values 0/2/26 are stored negative
                $summary = $summaryByUser->get($user->id, collect());
                $total_present_days = (float) ($summary['1'] ?? 0);
                $absentDays = abs((float) ($summary['0'] ?? 0));
                $deductable_late_days = (int) abs((float) ($summary['2'] ?? 0));
                $late_attendance_consideration_requests = (float) ($summary['27'] ?? 0);
                $net_deductable_late_days = max($deductable_late_days - $late_attendance_consideration_requests, 0);
                $unpaidLeaveDeduction = abs((float) ($summary['26'] ?? 0));
                $payable_days = (float) ($summary['25'] ?? 0);
                $mealCount = (int) ($summary['28'] ?? 0);

                // summary rows are now written by hr-admin PayrollAttendanceSummaryController, not here
                // $attendance_summary_value_list = [
                    // ['type'=>'0', 'value'=>$absentDays.(-1), 'year'=>$generateYear, 'month'=>$generateMonth, 'employee_user_id'=>$user->id, 'created_at'=>date('Y-m-d H:i:s'), 'created_by'=>getUserId()],
                    // ['type'=>'1', 'value'=>$total_present_days, 'year'=>$generateYear, 'month'=>$generateMonth, 'employee_user_id'=>$user->id, 'created_at'=>date('Y-m-d H:i:s'), 'created_by'=>getUserId()],
                    // ['type'=>'2', 'value'=>$deductable_late_days.(-1), 'year'=>$generateYear, 'month'=>$generateMonth, 'employee_user_id'=>$user->id, 'created_at'=>date('Y-m-d H:i:s'), 'created_by'=>getUserId()],
                    // ['type'=>'8', 'value'=>$paidLeaveDays, 'year'=>$generateYear, 'month'=>$generateMonth, 'employee_user_id'=>$user->id, 'created_at'=>date('Y-m-d H:i:s'), 'created_by'=>getUserId()],
                    // ['type'=>'9', 'value'=>$holidayDays, 'year'=>$generateYear, 'month'=>$generateMonth, 'employee_user_id'=>$user->id, 'created_at'=>date('Y-m-d H:i:s'), 'created_by'=>getUserId()],
                    // ['type'=>'17', 'value'=>$weekendDays, 'year'=>$generateYear, 'month'=>$generateMonth, 'employee_user_id'=>$user->id, 'created_at'=>date('Y-m-d H:i:s'), 'created_by'=>getUserId()],
                    // ['type'=>'25', 'value'=>$payable_days, 'year'=>$generateYear, 'month'=>$generateMonth, 'employee_user_id'=>$user->id, 'created_at'=>date('Y-m-d H:i:s'), 'created_by'=>getUserId()],
                    // ['type'=>'26', 'value'=>$unpaidLeaveDeduction.(-1), 'year'=>$generateYear, 'month'=>$generateMonth, 'employee_user_id'=>$user->id, 'created_at'=>date('Y-m-d H:i:s'), 'created_by'=>getUserId()],
                    // ['type'=>'27', 'value'=>$late_attendance_consideration_requests, 'year'=>$generateYear, 'month'=>$generateMonth, 'employee_user_id'=>$user->id, 'created_at'=>date('Y-m-d H:i:s'), 'created_by'=>getUserId()],
                // ];
// 
// 
                // //... insert data to PayrollAttendanceSummaryValues
                // foreach($attendance_summary_value_list as $item)
                // {
                    // $PayrollAttendanceSummaryValues[] = [
                        // 'type'=>$item['type'],
                        // 'value'=>$item['value'],
                        // 'year'=>$item['year'],
                        // 'month'=>$item['month'],
                        // 'employee_user_id'=>$item['employee_user_id'],
                        // 'created_at'=>$item['created_at'],
                        // 'created_by'=>$item['created_by'],
                    // ];
                // }

                
                $gross_payable = self::wholeTaka($gross_salary_of_1_day * $payable_days);
                
                
                
                // late: cut from payable days (summary type 25), not deducted as head 15
                /*
                if ($net_deductable_late_days > 0) {
                    $deductable_late_minutes = $user->hasOfficialInformation->attendanceLogs?->where('attendance_status', 2)->sum(function ($log) {
                        if ($log->attendance?->shift_start_time && $log->in_time) {
                            $shiftStart = \Carbon\Carbon::parse($log->attendance->shift_start_time);
                            $clockIn = \Carbon\Carbon::parse($log->in_time);
                            return max(0, $clockIn->diffInMinutes($shiftStart, false));
                        }
                        return 0;
                    });
                    //$deductable_late_minutes = $user->hasOfficialInformation->hasLateAttendanceRecords?->sum('late_minutes') ?? 0; // this is basically for "deductable" late attendance records

                    $late_deductable_amount = 0;
                    $salary = $gross_salary_of_1_day;
                    
                    if ($late_deduction_policy && $late_deduction_policy->deduction_from == 'Gross') {
                        $salary = $gross_salary_of_1_day;
                    }

                    if ($late_deduction_policy && $late_deduction_policy->deduction_from == 'Basic') {
                        $salary = $basic_salary_of_1_day;
                    }

                    if ($late_deduction_policy && $late_deduction_policy->deduction_basis == 'Day') {
                        $late_deductable_amount = $salary * $net_deductable_late_days;
                    }

                    if ($late_deduction_policy && $late_deduction_policy->deduction_basis == 'Minutes') {
                        $late_deductable_amount = $salary * ($deductable_late_minutes / 60);
                    }
                    $late_deductable_amount = round($late_deductable_amount); // whole taka, like PF

                    //... need to check that late deduction amount already in "payroll_pre_salary_sheet_deductions" table or not
                    $existedLateDeductionRows = $user
                        ->hasOfficialInformation
                        ->hasPayrollPreSalarySheetDeductions?->
                        where('employee_user_id', $user->id)->where('type', 'late')
                        ;


                    $isLateDeductionExist = $existedLateDeductionRows->count() > 0;

                    if ($late_deductable_amount > 0) {

                        if($isLateDeductionExist == false)
                        {
                            $total_deductable += $late_deductable_amount;
                            $PayrollPreSalarySheetDeduction[] = [
                                'salary_sheet_temp_id' => null,
                                'employee_id_for_mapping' => $user->id,
                                'employee_user_id' => $user->id,
                                'child_data_identifier_key_incoming' => '',
                                'amount' => $late_deductable_amount,
                                'type' => 'late',
                                'created_at' => date('Y-m-d H:i:s'),
                                'created_user_id' => getUserId(),
                            ];
                        }
                        else
                        {
                            // reuse the saved row; read it from the row, not the collection (that throws), whole taka like PF
                            $late_deductable_amount = round((float) $existedLateDeductionRows->first()->amount);
                            $total_deductable += $late_deductable_amount;
                        }

                        $PayrollSalarySheetHeadsTemp[] = [
                            'salary_sheet_temp_id' => null,
                            'employee_id_for_mapping' => $user->id,
                            'employee_user_id' => $user->id,
                            'head_id' => 15, //late
                            'value' => $late_deductable_amount,
                            'is_earning' => 0,
                            'created_user_id' => getUserId(), // todo:: need a system user id
                            'created_at' => date('Y-m-d H:i:s'),
                        ];
                    }
                }
                */

                //... calculate meal deductions
                $total_meal_cost_this_month = 0;
                // meal count (summary type 28) already nets meal pauses + weekend duty.
                // A Meal Manage count already leaves out free days and days without the meal facility, so it is
                // charged as it is: turning the meal off / free after the month does not undo meals eaten in it.
                // A manual count (fixed attendance) is charged only for a mealable, non-free employee.
                $mealCharged = !$manualMealUsers->has($user->id)
                    || ($user->hasOfficialInformation->is_mealable == 1 && $user->hasOfficialInformation->is_free_meal == 0);
                if ($mealCount > 0 && $mealCharged) {
                    $meal_rate = $user->hasOfficialInformation->per_meal_cost == 0 || $user->hasOfficialInformation->per_meal_cost == null ? $meal_rate : $user->hasOfficialInformation->per_meal_cost;

                    $total_meal_cost_this_month = self::wholeTaka($mealCount * $meal_rate);
                    Log::info('total_meal_cost_this_month', ['meal_count'=>$mealCount, 'meal_cost'=>$total_meal_cost_this_month]);

                    if ($total_meal_cost_this_month > 0) {
                        $total_deductable += $total_meal_cost_this_month;
                        $PayrollPreSalarySheetDeduction[] = [
                            'salary_sheet_temp_id' => null,
                            'employee_id_for_mapping' => $user->id,
                            'employee_user_id' => $user->id,
                            'child_data_identifier_key_incoming' => 'meal_cost_' . $user->id . '_' . $payload['salary_calculate_month_year'],
                            'amount' => $total_meal_cost_this_month,
                            'type' => 'meal',
                            'created_at' => date('Y-m-d H:i:s'),
                            'created_user_id' => getUserId(),
                        ];
                        $PayrollSalarySheetHeadsTemp[] = [
                            'salary_sheet_temp_id' => null,
                            'employee_id_for_mapping' => $user->id,
                            'employee_user_id' => $user->id,
                            'head_id' => 13, //meal
                            'value' => $total_meal_cost_this_month,
                            'is_earning' => 0,
                            'created_user_id' => getUserId(), // todo:: need a system user id
                            'created_at' => date('Y-m-d H:i:s'),
                        ];
                    }
                }

                //...... calculate late deductions
                //.... send notification to every employee that his/her salary is processed
                //deduction type -> 'loan','pr-done','absent-done','pf-done','meal-done','late-done','ait-done', 'ot'

                //...... absent: left out of payable days, not shown / deducted in Others Deduction (head 16)
                /*
                //...... calculate absent deductions
                
                $absentDeduction = round($absentDays * $gross_salary_of_1_day); // whole taka, like PF // $basic_salary_of_1_day
                if($absentDeduction > 0){
                    $total_deductable += $absentDeduction;

                    $PayrollPreSalarySheetDeduction[] = [
                        'salary_sheet_temp_id' => null,
                        'employee_id_for_mapping' => $user->id,
                        'employee_user_id' => $user->id,
                        'child_data_identifier_key_incoming' => 'absent_deduction_' . $user->id . '_' . $payload['salary_calculate_month_year'],
                        'amount' => $absentDeduction,
                        'type' => 'absent',
                        'created_at' => date('Y-m-d H:i:s'),
                        'created_user_id' => getUserId(),
                    ];

                    $PayrollSalarySheetHeadsTemp[] = [
                        'salary_sheet_temp_id' => null,
                        'employee_id_for_mapping' => $user->id,
                        'employee_user_id' => $user->id,
                        'head_id' => 16, //absent
                        'value' => $absentDeduction,
                        'is_earning' => 0,
                        'created_user_id' => getUserId(), // todo:: need a system user id
                        'created_at' => date('Y-m-d H:i:s'),
                    ];


                }
                */


                // calculate unpaid leave deduction 
                //... salary_head = 19 = unpaid leave


                // unpaid leave: cut from payable days (summary type 26 -> 25), not deducted as head 19
                /*
                 $existedUnPaidDeductionRows = $user
                        ->hasOfficialInformation
                        ->hasPayrollPreSalarySheetDeductions?->
                        where('employee_user_id', $user->id)->where('type', 'unpaid_leave')
                        ;

                // a saved unpaid_leave row wins; otherwise unpaid leave days x one day's gross, whole taka like PF
                $unpaidLeaveAmount = $existedUnPaidDeductionRows->count() > 0
                    ? round((float) $existedUnPaidDeductionRows->first()->amount)
                    : round($unpaidLeaveDeduction * $gross_salary_of_1_day); // $basic_salary_of_1_day
                if ($unpaidLeaveAmount > 0) {
                    $total_deductable += $unpaidLeaveAmount;

                    // head row so the amount shows in the sheet's breakdown (Others), not only in the total
                    $PayrollSalarySheetHeadsTemp[] = [
                        'salary_sheet_temp_id' => null,
                        'employee_id_for_mapping' => $user->id,
                        'employee_user_id' => $user->id,
                        'head_id' => 19, //unpaid leave
                        'value' => $unpaidLeaveAmount,
                        'is_earning' => 0,
                        'created_user_id' => getUserId(), // todo:: need a system user id
                        'created_at' => date('Y-m-d H:i:s'),
                    ];
                }
                */


                // employee AIT calculaiton
                Log::info("AIT user id: $user->id, ait_eligible: $user->hasOfficialInformation->ait_eligible");
                if ($user->hasOfficialInformation->ait_eligible);
                if ($user->hasOfficialInformation->ait_eligible == 1) {
                    Log::info("AIT");
                    $hasAitPause = $user->hasOfficialInformation->hasMealLoanAitPfEtcPauses()
                        ?->where('pause_month', $generateMonth)
                        ->where('pause_year', $generateYear)
                        ->where('pause_type', 4)       // 4 = ait deduction pause
                        ->where('approval_status', 1)  // 1 = approved
                        ->exists() ?? 0;
                        Log::info("AIT hasAitPause: ",[$hasAitPause]);



                    if ($user->hasOfficialInformation->ait_deduction_basis == 'fixed') {
                        $ait_amount = $user->hasOfficialInformation->ait_amount;
                    } elseif ($user->hasOfficialInformation->ait_deduction_basis == 'basic') {
                        // $basicAmount = PayrollSalaryHead::join('salary_heads', 'payroll_salary_heads.salary_head_id', '=', 'salary_heads.id')
                        //                 ->where('employee_user_id', $user->id)
                        //                 ->where('salary_heads.is_percentage_determiner', true)
                        //                 ->first()->amount;

                        $ait_amount = ($user->hasOfficialInformation->ait_ptc / 100) * $basicSalary; //calculation to be updated
                    } elseif ($user->hasOfficialInformation->ait_deduction_basis == 'gross') {
                        $ait_amount = ($user->hasOfficialInformation->ait_ptc / 100) * $user->hasOfficialInformation->gross_salary;
                    } else {
                        //$ait_amount = ($user->hasOfficialInformation->ait_ptc / 100) * $user->hasOfficialInformation->gross_salary;

                        $ait_amount = $user->hasOfficialInformation->ait_amount;// temporary calculation
                    }
                    $ait_amount = self::wholeTaka($ait_amount); // a % of basic / gross can carry paisa

                    Log::info("AIT ait_amount: $ait_amount");
                    if ($ait_amount > 0 && ($hasAitPause == false || $hasAitPause == 0 || $hasAitPause == null || trim($hasAitPause) == '')) {
                        Log::info("AIT ait_amount: $ait_amount");
                        $total_deductable += $ait_amount;
                        $PayrollPreSalarySheetDeduction[] = [
                            'salary_sheet_temp_id' => null,
                            'employee_id_for_mapping' => $user->id,
                            'employee_user_id' => $user->id,
                            'child_data_identifier_key_incoming' => 'ait_deduction_' . $user->id . '_' . $payload['salary_calculate_month_year'],
                            'amount' => $ait_amount,
                            'type' => 'ait',
                            'created_at' => date('Y-m-d H:i:s'),
                            'created_user_id' => getUserId(),
                        ];

                        $PayrollSalarySheetHeadsTemp[] = [
                            'salary_sheet_temp_id' => null,
                            'employee_id_for_mapping' => $user->id,
                            'employee_user_id' => $user->id,
                            'head_id' => 11, //ait
                            'value' => $ait_amount,
                            'is_earning' => 0,
                            'created_user_id' => getUserId(), // todo:: need a system user id
                            'created_at' => date('Y-m-d H:i:s'),
                        ];
                    }
                }

                // employee PF calculaiton
                // no PF when employed fewer calendar days of the salary month (joining date to month end) than the
                // policy's pf_min_working_days (15 if unset; 0 = always). Separated employees are inactive and never
                // reach here. Exactly the minimum still pays PF.
                $pfMonthStart = date('Y-m-01', strtotime($payload['salary_calculate_month_year']));
                $pfJoining    = $user->hasOfficialInformation->joining_date;
                $daysEmployed = ($pfJoining && $pfJoining > $pfMonthStart)
                    ? (int) date('t', strtotime($pfMonthStart)) - (int) date('j', strtotime($pfJoining)) + 1
                    : (int) date('t', strtotime($pfMonthStart));
                // a rejoined employee: without the days between the last working day and the rejoin
                foreach ($rejoinGapsByUser[$user->id] ?? [] as $gap) {
                    $gapFrom = max($gap->last_working_day, date('Y-m-d', strtotime("$pfMonthStart -1 day")));
                    $gapTo = min($gap->rejoin_date, date('Y-m-d', strtotime("$pfMonthStart +1 month")));
                    $daysEmployed -= max(0, (int) round((strtotime($gapTo) - strtotime($gapFrom)) / 86400) - 1);
                }
                // no PF from the month after the employee turns the policy's deduction_age (users.date_of_birth;
                // the birthday month still pays). Blank/0 age or no birth date = no age limit.
                $pfDeductionAge = (int) ($user->hasOfficialInformation->employeePfPolicy?->deduction_age ?? 0);
                $pfBirthDate    = $user->date_of_birth;
                $pfUnderAge     = !$pfDeductionAge || !$pfBirthDate || (int) substr($pfBirthDate, 0, 4) <= 0
                    || date('Y-m', strtotime($pfBirthDate . " +{$pfDeductionAge} years")) >= date('Y-m', strtotime($pfMonthStart));
                Log::info('user->hasOfficialInformation->employeePfPolicy', [$user->hasOfficialInformation->employeePfPolicy,$user->hasOfficialInformation->pf_eligibility_status]);
                if ($user->hasOfficialInformation->pf_eligibility_status == 1 && $user->hasOfficialInformation->employeePfPolicy != null
                    && $daysEmployed >= (int) ($user->hasOfficialInformation->employeePfPolicy->pf_min_working_days ?? 15)
                    && $pfUnderAge) {
                    Log::info("Yesss");
                    $employeePfPolicyMaxDeduction = $user->hasOfficialInformation->employeePfPolicy?->max_deduction_amount ?? 3000; // cap when the policy has none
                    // $employeePfPercentage = SalaryHead::where('id', 12)->first()->percentage;
                    // $employeePfAmount = $user->hasOfficialInformation->gross_salary * ($employeePfPercentage / 100);
                    $employeePfAmount = $user->hasOfficialInformation->hasSalaryStructure?->where('salary_head_id', 12)->first()?->amount ?? 0;
                    // PF is always deducted as a whole taka (paisa dropped)
                    $pf_amount = self::wholeTaka(min((float) $employeePfAmount, (float) $employeePfPolicyMaxDeduction));

                    Log::info("pf_amount",[$pf_amount]);

                    $hasPfPause = $user->hasOfficialInformation->hasMealLoanAitPfEtcPauses()
                        ?->where('pause_month', $generateMonth)
                        ->where('pause_year', $generateYear)
                        ->where('pause_type', 5)       // 5 = pf deduction pause
                        ->where('approval_status', 1)  // 1 = approved
                        ->exists() ?? 0;

                    if ($pf_amount > 0 && !$hasPfPause) {
                        $PayrollPreSalarySheetDeduction[] = [
                            'salary_sheet_temp_id' => null,
                            'employee_id_for_mapping' => $user->id,
                            'employee_user_id' => $user->id,
                            'child_data_identifier_key_incoming' => 'pf_deduction_' . $user->id . '_' . $payload['salary_calculate_month_year'],
                            'amount' => $pf_amount,
                            'type' => 'pf',
                            'created_at' => date('Y-m-d H:i:s'),
                            'created_user_id' => getUserId(),
                        ];
                        $total_deductable += $pf_amount;

                        //....prepare data for employee pf contribution table
                        $latestPfContribution = $user->hasOfficialInformation->hasPfContribution()
                            ?->whereNull('deleted_at')
                            ->whereNull('deleted_by')
                            ->orderBy('effective_date', 'desc')
                            ->first();

                        $previousCumulativeAmount = $latestPfContribution?->cumulative_amount ?? 0;

                        $EmployeePfContribution[] = [
                            'salary_sheet_temp_id' => null,
                            'employee_id_for_mapping' => $user->id,
                            'child_data_identifier_key_incoming' => 'pf_deduction_' . $user->id . '_' . $payload['salary_calculate_month_year'],
                            'effective_date' => date('Y-m-t', strtotime("$generateYear-$generateMonth")),
                            'employee_pf_policy_id' => $user->hasOfficialInformation->employeePfPolicy?->id,
                            'employee_user_id' => $user->id,
                            'employee_contribution_amount' => $pf_amount,
                            'employer_contribution_amount' => $pf_amount,
                            'cumulative_amount' => $pf_amount + $previousCumulativeAmount,
                            'created_user_id' => getUserId(), // todo:: need a system user id
                            'created_at' => date('Y-m-d H:i:s'),
                        ];

                        $PayrollSalarySheetHeadsTemp[] = [
                            'salary_sheet_temp_id' => null,
                            'employee_id_for_mapping' => $user->id,
                            'employee_user_id' => $user->id,
                            'head_id' => 12, //pf
                            'value' => $pf_amount,
                            'is_earning' => 0,
                            'created_user_id' => getUserId(), // todo:: need a system user id
                            'created_at' => date('Y-m-d H:i:s'),
                        ];
                    }
                }
                //.... others deductions (fuel etc.) -- a fixed monthly amount like meal / AIT / PF,
                // so taken in full before loans and PR (not capped by net salary)
                foreach ($othersDeductionsByUser[$user->id] ?? [] as $headId => $amount) {
                    $total_deductable += $amount;
                    $PayrollSalarySheetHeadsTemp[] = [
                        'salary_sheet_temp_id' => null,
                        'employee_id_for_mapping' => $user->id,
                        'employee_user_id' => $user->id,
                        'head_id' => $headId,
                        'value' => $amount,
                        'is_earning' => 0,
                        'created_user_id' => getUserId(), // todo:: need a system user id
                        'created_at' => date('Y-m-d H:i:s'),
                    ];
                }

                //.... process and gather other regular salary components(like basic salary, allowances, deductions(attendance related), etc.)
                //get Payroll salary heads ( individual employee employee salary heads like: basic, medical, House rent etc)
                //.... get salary components data of this employee
                $head_amounts = $user->hasOfficialInformation->hasSalaryStructure?->where('is_earning', 1);
                //Log::info('head_amounts', ['head_amounts' => $head_amounts]);

                // earn only the payable days: every earning head is prorated by payable_days / days in month,
                // so total_earning (the sheet's Gross Payable) = gross / days * payable days. Absent, unpaid leave
                // and late are cut there once. A new joiner has no logs before joining_date, so payable days
                // already cover only the days since joining.
                $monthStart = date('Y-m-01', strtotime($payload['salary_calculate_month_year']));
                $daysInMonth = (int) date('t', strtotime($monthStart));
                $earnFactor = max(0, min(1, $payable_days / $daysInMonth));

                // whole taka only: the earning total is floored once, every head is floored, and the
                // taka the head floors lose go one each to the heads that dropped the biggest fraction,
                // so the heads still add up to the total (13333.33 + 6666.67 stays 20000, not 19999)
                $exactHeads = [];
                foreach ($head_amounts ?? [] as $head) {
                    if ($head->amount > 0) {
                        $exactHeads[] = [$head, round($head->amount * $earnFactor, 2)];
                    }
                }
                $earningTotal = self::wholeTaka(array_sum(array_column($exactHeads, 1)));
                $headValues = array_map(fn ($e) => self::wholeTaka($e[1]), $exactHeads);
                $byFraction = array_keys($exactHeads);
                usort($byFraction, fn ($a, $b) => (($exactHeads[$b][1] - $headValues[$b]) <=> ($exactHeads[$a][1] - $headValues[$a])) ?: $a <=> $b);
                foreach (array_slice($byFraction, 0, max(0, $earningTotal - array_sum($headValues))) as $i) {
                    $headValues[$i]++;
                }

                //.... insert salary to TempSalary
                foreach ($exactHeads as $i => [$head]) {
                    $PayrollSalarySheetHeadsTemp[] = [
                        'salary_sheet_temp_id' => null,
                        'employee_id_for_mapping' => $user->id,
                        'employee_user_id' => $user->id,
                        'head_id' => $head->salary_head_id,
                        'value' => $headValues[$i],
                        'is_earning' => $head->is_earning,
                        'created_user_id' => getUserId(), // todo:: need a system user id
                        'created_at' => date('Y-m-d H:i:s'),
                    ];
                }
                $total_earning += $earningTotal;
                foreach ($arrearsByUser[$user->id] ?? [] as $arrear) {
                    $amount = round((float) $arrear->increment_amount * (int) $arrear->arrear_months);
                    $total_earning += $amount;
                    $PayrollSalarySheetHeadsTemp[] = [
                        'salary_sheet_temp_id' => null,
                        'employee_id_for_mapping' => $user->id,
                        'employee_user_id' => $user->id,
                        'head_id' => $arrearHeadId,
                        'value' => $amount,
                        'is_earning' => 1,
                        'created_user_id' => getUserId(),
                        'created_at' => date('Y-m-d H:i:s'),
                    ];
                }

                //.... negative salary of earlier months (final sheet net < 0), taken in full
                // before loans/PR; the row is closed at this month's final generate
                $carryTotal = 0;
                foreach ($negativeCarryByUser[$user->id] ?? [] as $carry) {
                    $amount = round((float) $carry->amount, 2);
                    $total_deductable += $amount;
                    $carryTotal = round($carryTotal + $amount, 2);
                    $PayrollPreSalarySheetDeduction[] = [
                        'salary_sheet_temp_id' => null,
                        'employee_id_for_mapping' => $user->id,
                        'employee_user_id' => $user->id,
                        'child_data_identifier_key_incoming' => 'negative_salary_balance_' . $carry->id,
                        'amount' => $amount,
                        'type' => 'negative_carry',
                        'year' => $generateYear,
                        'month' => $generateMonth,
                        'is_auto_clean' => 1,
                        'created_at' => date('Y-m-d H:i:s'),
                        'created_user_id' => getUserId(),
                    ];
                }
                if ($carryTotal > 0) {
                    $PayrollSalarySheetHeadsTemp[] = [
                        'salary_sheet_temp_id' => null,
                        'employee_id_for_mapping' => $user->id,
                        'employee_user_id' => $user->id,
                        'head_id' => self::NEGATIVE_CARRY_HEAD,
                        'value' => $carryTotal,
                        'is_earning' => 0,
                        'created_user_id' => getUserId(), // todo:: need a system user id
                        'created_at' => date('Y-m-d H:i:s'),
                    ];
                }

                //.... loan / pf_loan / advance installments -- taken in full, even when
                // that makes net salary negative (the negative is carried to the next
                // month at final generate). Only the pending deduction is written here
                // (is_auto_clean = 1, regenerated on every temp run); the loan balance,
                // schedule row and ledger are settled when the final salary sheet is
                // generated.
                $loanHeadTotals = [];
                foreach ($dueLoanRowsByUser[$user->id] ?? [] as $due) {
                    $deduct = self::wholeTaka($due->remaining);
                    if ($deduct <= 0) {
                        continue;
                    }
                    $total_deductable += $deduct;

                    $PayrollPreSalarySheetDeduction[] = [
                        'salary_sheet_temp_id' => null,
                        'employee_id_for_mapping' => $user->id,
                        'employee_user_id' => $user->id,
                        'child_data_identifier_key_incoming' => $due->loan_key,
                        'amount' => $deduct,
                        'type' => 'loan',
                        'year' => $generateYear,
                        'month' => $generateMonth,
                        'is_auto_clean' => 1,
                        'created_at' => date('Y-m-d H:i:s'),
                        'created_user_id' => getUserId(),
                    ];

                    $headId = self::LOAN_HEADS[$due->type];
                    $loanHeadTotals[$headId] = round(($loanHeadTotals[$headId] ?? 0) + $deduct, 2);
                }
                foreach ($loanHeadTotals as $headId => $value) {
                    $PayrollSalarySheetHeadsTemp[] = [
                        'salary_sheet_temp_id' => null,
                        'employee_id_for_mapping' => $user->id,
                        'employee_user_id' => $user->id,
                        'head_id' => $headId,
                        'value' => $value,
                        'is_earning' => 0,
                        'created_user_id' => getUserId(), // todo:: need a system user id
                        'created_at' => date('Y-m-d H:i:s'),
                    ];
                }

                //.... PR (problem register / damage) installments -- after the
                // loans, in full like them. Each PR deducts min(installment, balance).
                // Only a pause linked to that PR skips it. The balance is reduced at
                // final salary.
                $prTotal = 0;
                foreach ($user->hasOfficialInformation->hasPrProblemRegisterAccousedPerson ?? [] as $item) {
                    $prKey = 'pr_problem_register_accoused_persons_' . $item->id;
                    if (in_array($prKey, $pausedPrKeys, true)) {
                        continue;
                    }
                    // the judgement may start the deduction in a later month (null = straight away)
                    if ($item->deduction_start && substr($item->deduction_start, 0, 7) > sprintf('%04d-%02d', $generateYear, $generateMonth)) {
                        continue;
                    }
                    $deduct = self::wholeTaka(min((float) $item->installment_amount, (float) $item->balance));
                    if ($deduct <= 0) {
                        continue;
                    }
                    $total_deductable += $deduct;
                    $prTotal = round($prTotal + $deduct, 2);

                    $PayrollPreSalarySheetDeduction[] = [
                        'salary_sheet_temp_id' => null,
                        'employee_id_for_mapping' => $user->id,
                        'employee_user_id' => $user->id,
                        'child_data_identifier_key_incoming' => $prKey,
                        'amount' => $deduct,
                        'type' => 'pr',
                        'year' => $generateYear,
                        'month' => $generateMonth,
                        'is_auto_clean' => 1,
                        'created_at' => date('Y-m-d H:i:s'),
                        'created_user_id' => getUserId(),
                    ];
                }
                if ($prTotal > 0) {
                    $PayrollSalarySheetHeadsTemp[] = [
                        'salary_sheet_temp_id' => null,
                        'employee_id_for_mapping' => $user->id,
                        'employee_user_id' => $user->id,
                        'head_id' => 14, //pr
                        'value' => $prTotal,
                        'is_earning' => 0,
                        'created_user_id' => getUserId(), // todo:: need a system user id
                        'created_at' => date('Y-m-d H:i:s'),
                    ];
                }

                // get cash , bank , mfs amount (all 0 when net is negative)
                $cashBankMfs = $this->getCashBankMfsAmount($user->hasOfficialInformation, round($total_earning - $total_deductable, 2));


                // employee total salary calculation
                $unit = $unitByUser[$user->id] ?? $user->hasOfficialInformation;
                $PayrollSalarySheetTemp[] = [
                    'employee_user_id' => $user->id,
                    // unit from the attendance summary (EOI when it has none); salarySheetGenerate copies it to the final sheet
                    'branch_id' => $unit->branch_id,
                    'department_id' => $unit->department_id,
                    'section_id' => $unit->section_id,
                    'sub_section_id' => $unit->sub_section_id,
                    'total_earning' => $total_earning,
                    'total_deductable' => $total_deductable,
                    'gross_payable' => $gross_payable,
                    'net_salary_payable' => $total_earning - $total_deductable,
                    'month' => $generateMonth,
                    'year' => $generateYear,
                    'cash_payable' => $cashBankMfs['cash'],
                    'bank_payable' => $cashBankMfs['bank'],
                    'mfs_payable' => $cashBankMfs['mfs'],
                    'from_date' => date("Y-m-01", strtotime($payload['salary_calculate_month_year'])),
                    'to_date' => date("Y-m-t", strtotime($payload['salary_calculate_month_year'])),
                    'created_user_id' => getUserId(), // todo:: need a system user id
                    'created_at' => date('Y-m-d H:i:s'),
                ];
            });
        RunTracker::metric('employees', $PayrollSalarySheetTemp ? count($PayrollSalarySheetTemp) : 0);  // salary rows written
        if ($PayrollSalarySheetTemp && count($PayrollSalarySheetTemp) > 0) {
            DB::transaction(function () use (
                $PayrollSalarySheetTemp,
                $PayrollAttendanceSummaryValues,
                $PayrollSalarySheetHeadsTemp,
                $PayrollPreSalarySheetDeduction,
                $PayrollSalaryAdvanceLoanNOtherInstallment,
                $payrollAccruedAllowanceIncome,
                $EmployeePfContribution,
                $payload
            ) {
                $month = date('n', strtotime($payload['salary_calculate_month_year']));
                $year  = date('Y', strtotime($payload['salary_calculate_month_year']));

                if (count($PayrollSalarySheetTemp) > 0) {

                    // branch-wise regenerate: payload employeeIds = employees of the selected branch(es).
                    // only their old rows for this month get deleted, other branches stay untouched.
                    // no employeeIds in payload = whole month regenerate.
                    $scopeEmployeeIds = (isset($payload['employeeIds']) && count($payload['employeeIds']) > 0)
                        ? array_values(array_unique(array_map('intval', $payload['employeeIds'])))
                        : null;

                    // ধাপ ০: এই মাস-বছরের scope এর মধ্যে থাকা আগের data মুছে ফেলো (child আগে, parent পরে)
                    $oldIds = DB::table('payroll_salary_sheet_temp')
                        ->where('month', $month)
                        ->where('year', $year)
                        ->when($scopeEmployeeIds !== null, fn ($q) => $q->whereIn('employee_user_id', $scopeEmployeeIds))
                        ->pluck('id');

                    // attendance summary values are owned by hr-admin Attendance Summary page now -- never delete here
                    // DB::table('payroll_attendance_summary_values')
                    //     ->where('month', $month)
                    //     ->where('year', $year)
                    //     ->when($scopeEmployeeIds !== null, fn ($q) => $q->whereIn('employee_user_id', $scopeEmployeeIds))
                    //     ->delete();
                        

                    if ($oldIds->isNotEmpty()) {
                        DB::table('payroll_salary_sheet_heads_temp')->whereIn('salary_sheet_temp_id', $oldIds)->delete();
                        DB::table('payroll_salary_sheet_temp')->whereIn('id', $oldIds)->delete();
                        DB::table('payroll_pre_salary_sheet_deductions')->whereIn('salary_sheet_temp_id', $oldIds)->delete(); // todo:: need to reconstruct this part with new logic
                        DB::table('payroll_salary_loan_advance_n_other_installments')->whereIn('salary_sheet_temp_id', $oldIds)->delete(); // todo:: need to reconstruct this part with new logic
                        //DB::table('payroll_accrued_allowance_income')->whereIn('salary_sheet_temp_id', $oldIds)->delete(); // todo:: need to reconstruct this part with new logic
                        //DB::table('employee_pf_contribution')->whereIn('salary_sheet_temp_id', $oldIds)->delete();
                    }
                    // insert payroll salary sheet temp
                    foreach (array_chunk($PayrollSalarySheetTemp, 500) as $chunk) {
                        DB::table('payroll_salary_sheet_temp')->insert($chunk);
                    }

                    // ধাপ ২: mapping বানাও — employee_user_id => id (শুধু এই run এ insert হওয়া row গুলো)
                    $generatedEmployeeIds = array_values(array_unique(array_column($PayrollSalarySheetTemp, 'employee_user_id')));
                    $idMap = DB::table('payroll_salary_sheet_temp')
                        ->where('month', $month)
                        ->where('year', $year)
                        ->whereIn('employee_user_id', $generatedEmployeeIds)
                        ->pluck('id', 'employee_user_id');

                    // ধাপ ৩: child array গুলোতে salary_sheet_temp_id বসাও, mapping key ফেলে দাও
                    $PayrollSalarySheetHeadsFinal = array_map(function ($row) use ($idMap) {
                        $row['salary_sheet_temp_id'] = $idMap[$row['employee_id_for_mapping']] ?? null;
                        unset($row['employee_id_for_mapping']);
                        return $row;
                    }, $PayrollSalarySheetHeadsTemp);

                    // ধাপ ৪: child table batch insert (chunk করে)
                    foreach (array_chunk($PayrollSalarySheetHeadsFinal, 500) as $chunk) {
                        DB::table('payroll_salary_sheet_heads_temp')->insert($chunk);
                    }
                    // ধাপ 5: child array গুলোতে salary_sheet_temp_id বসাও, mapping key ফেলে দাও
                    $PayrollPreSalarySheetDeductionFinal = array_map(function ($row) use ($idMap) {
                        $row['salary_sheet_temp_id'] = $idMap[$row['employee_id_for_mapping']] ?? null;
                        unset($row['employee_id_for_mapping']);
                        // a batch insert takes its column list from the first row, so
                        // every row needs the same keys in the same order (only loan
                        // rows carry year/month)
                        $row += ['year' => null, 'month' => null, 'is_auto_clean' => 1];
                        ksort($row);
                        return $row;
                    }, $PayrollPreSalarySheetDeduction);

                    // ধাপ 6: child table batch insert (chunk করে)
                    foreach (array_chunk($PayrollPreSalarySheetDeductionFinal, 500) as $chunk) {
                        DB::table('payroll_pre_salary_sheet_deductions')->insert($chunk);
                    }

                    // ধাপ 5: child array গুলোতে salary_sheet_temp_id বসাও, mapping key ফেলে দাও
                    $PayrollSalaryAdvanceLoanNOtherInstallmentFinal = array_map(function ($row) use ($idMap) {
                        $row['salary_sheet_temp_id'] = $idMap[$row['employee_id_for_mapping']] ?? null;
                        unset($row['employee_id_for_mapping']);
                        return $row;
                    }, $PayrollSalaryAdvanceLoanNOtherInstallment);

                    // ধাপ 6: child table batch insert (chunk করে)
                    foreach (array_chunk($PayrollSalaryAdvanceLoanNOtherInstallmentFinal, 500) as $chunk) {
                        DB::table('payroll_salary_loan_advance_n_other_installments')->insert($chunk);
                    }

                    // // ধাপ 5: child array গুলোতে salary_sheet_temp_id বসাও, mapping key ফেলে দাও
                    // $payrollAccruedAllowanceIncomeFinal = array_map(function ($row) use ($idMap) {
                    //     $row['salary_sheet_temp_id'] = $idMap[$row['employee_id_for_mapping']] ?? null;
                    //     unset($row['employee_id_for_mapping']);
                    //     return $row;
                    // }, $payrollAccruedAllowanceIncome);

                    // // ধাপ 6: child table batch insert (chunk করে)
                    // foreach (array_chunk($payrollAccruedAllowanceIncomeFinal, 500) as $chunk) {
                    //     DB::table('payroll_accrued_allowance_income')->insert($chunk);
                    // }

                    // // ধাপ 5: child array গুলোতে salary_sheet_temp_id বসাও, mapping key ফেলে দাও
                    // $EmployeePfContributionFinal = array_map(function ($row) use ($idMap) {
                    //     $row['salary_sheet_temp_id'] = $idMap[$row['employee_id_for_mapping']] ?? null;
                    //     unset($row['employee_id_for_mapping']);
                    //     return $row;
                    // }, $EmployeePfContribution);

                    // // ধাপ 6: child table batch insert (chunk করে)
                    // foreach (array_chunk($EmployeePfContributionFinal, 500) as $chunk) {
                    //     DB::table('employee_pf_contribution')->insert($chunk);
                    // }

                    // ধাপ 7: attendance summary values batch insert (chunk করে) — পুরনো data ধাপ ০ তে মুছে ফেলা হয়েছে
                    // written by hr-admin Attendance Summary page now
                    // Log::info("Attendance summary values: ".json_encode($PayrollAttendanceSummaryValues));
                    // if (count($PayrollAttendanceSummaryValues) > 0) {
                    //     foreach (array_chunk($PayrollAttendanceSummaryValues, 500) as $chunk) {
                    //         DB::table('payroll_attendance_summary_values')->insert($chunk);
                    //     }
                    // }
                }
            });

            createNotification("Salary sheet generated successfully for month $generateMonth/$generateYear",$payload['created_by'],);


        }
    }


    // get cash , bank , mfs amount
    private function getCashBankMfsAmount($data, $salaryPayable)
    {
        $bankLimit = max(0, self::wholeTaka($data->bank_pay_amount ?? 0));
        $remaining = max(0, self::wholeTaka($salaryPayable));
        $cash = $bank = $mfs = 0;

        // payment_modes: 1 Cash, 2 Bank, 3 Mobile Payment, 4 Bank + Cash
        switch ((int) ($data->salary_payment_mode ?? 1)) {
            case 2:
                $bank = $remaining;
                break;
            case 3:
                $mfs = $remaining;
                break;
            case 4:
                // deductions come off cash first, then bank: bank keeps its set amount while net covers it
                $bank = min($bankLimit, $remaining);
                $cash = $remaining - $bank;
                break;
            default:
                $cash = $remaining;
        }

        return [
            'cash' => $cash,
            'bank' => $bank,
            'mfs' => $mfs,
        ];
    }

    /**
     * Whole taka, paisa dropped (floor): 24583.67 -> 24583. Every amount the salary sheet
     * stores goes through here. Rounded to paisa first so float noise such as
     * 15000 * 29.5 / 30 = 14749.999999 still gives 14750, not 14749.
     */
    private static function wholeTaka($amount): int
    {
        return (int) floor(round((float) $amount, 2));
    }

    /**
     * Others deductions to take in $month/$year, keyed by employee_user_id then
     * head_id (amounts of one head summed). A row counts when its
     * payroll_salary_heads row is live and the linked payroll_others_deductions
     * entry is approved, running, its effective_from..effective_to covers the
     * month, and the employee has no approved monthly deduction pause for that
     * month (month-wise, whole year, or any date in the month -- same rule as
     * hr-admin PayrollOthersDeduction::PAUSE_COVERS_MONTH_SQL).
     *
     * @return array<int, array<int, int>> whole taka
     */
    private function othersDeductionRows(int $month, int $year, array $employeeIds): array
    {
        $monthStart = sprintf('%04d-%02d-01', $year, $month);

        $rows = DB::table('payroll_salary_heads as sh')
            ->join('salary_heads as h', 'h.id', '=', 'sh.salary_head_id')
            ->join('payroll_others_deductions as od', 'sh.child_data_identifier_key_incoming', '=', DB::raw("CONCAT('payroll_others_deductions_', od.id)"))
            ->where('h.head_category', self::OTHERS_DEDUCTION_HEAD_CATEGORY)
            ->whereNull('sh.deleted_at')
            ->whereNull('od.deleted_at')
            ->where('od.approval_status', 1) // approved
            ->where('od.status', 1)          // running (on hold / finished are skipped)
            ->where('od.effective_from', '<=', $monthStart)
            ->where(fn ($q) => $q->whereNull('od.effective_to')->orWhere('od.effective_to', '>=', $monthStart))
            ->whereNotExists(function ($q) use ($month, $year) {
                $q->select(DB::raw(1))
                    ->from('meal_loan_ait_pf_etc_pauses as p')
                    ->whereColumn('p.employee_user_id', 'od.employee_user_id')
                    ->where('p.pause_type', self::OTHERS_DEDUCTION_PAUSE_TYPE)
                    ->where('p.approval_status', 1)
                    ->whereNull('p.deleted_at')
                    ->where(function ($q) use ($month, $year) {
                        $q->where(fn ($q) => $q->where('p.pause_year', $year)->where('p.pause_month', $month))
                          ->orWhere(fn ($q) => $q->where('p.pause_year', $year)->whereNull('p.pause_month')->whereNull('p.pause_date'))
                          ->orWhere(fn ($q) => $q->whereYear('p.pause_date', $year)->whereMonth('p.pause_date', $month));
                    });
            })
            ->when($employeeIds, fn ($q) => $q->whereIn('sh.employee_user_id', $employeeIds))
            ->groupBy('sh.employee_user_id', 'sh.salary_head_id')
            ->selectRaw('sh.employee_user_id, sh.salary_head_id, SUM(sh.amount) AS amount')
            ->get();

        $byUser = [];
        foreach ($rows as $r) {
            $byUser[(int) $r->employee_user_id][(int) $r->salary_head_id] = self::wholeTaka($r->amount);
        }
        return $byUser;
    }

    /**
     * The open schedule row due in $month/$year for every running loan, keyed by
     * employee_user_id and ordered by recovery priority. A loan on hold has no
     * row to find (activateHold removes them); a loan paused for the month
     * through the loan module is skipped. Generic Service-Pause rows
     * (pause_type 2 without a loan link) are deliberately ignored -- they carry
     * nothing forward.
     *
     * @return array<int, object[]> each: loan_id, loan_key, type, schedule_id, remaining
     */
    private function dueLoanRows(int $month, int $year, array $employeeIds): array
    {
        $rows = DB::table('payroll_loan_installment_schedules as s')
            ->join('payroll_salary_advance_n_loans as l', 'l.id', '=', 's.payroll_salary_advance_n_loan_id')
            ->where('s.due_month', $month)
            ->where('s.due_year', $year)
            ->whereIn('s.status', ['pending', 'partially_paid'])
            ->whereNull('s.deleted_at')->whereNull('s.deleted_by')
            ->where('l.status', 'running')
            ->where('l.approval_status', 1)
            ->where('l.is_deduction_held', 0)
            ->whereNull('l.deleted_at')->whereNull('l.deleted_by')
            ->when(count($employeeIds) > 0, fn ($q) => $q->whereIn('l.employee_user_id', $employeeIds))
            ->whereNotExists(function ($q) use ($month, $year) {
                $q->select(DB::raw(1))
                    ->from('meal_loan_ait_pf_etc_pauses as p')
                    ->whereColumn('p.child_data_identifier_key_incoming', 'l.child_data_identifier_key_outgoing')
                    ->where('p.pause_type', 2) // 2 = loan installment deduction pause
                    ->where('p.pause_month', $month)
                    ->where('p.pause_year', $year)
                    ->where('p.approval_status', 1)
                    ->whereNull('p.deleted_at');
            })
            ->orderBy('s.installment_no')
            ->get([
                'l.id as loan_id',
                'l.employee_user_id',
                'l.type',
                'l.child_data_identifier_key_outgoing as loan_key',
                's.id as schedule_id',
                // shortfall_amount was already carried to a later row
                DB::raw('ROUND(s.scheduled_amount + s.carried_forward_in - s.paid_amount - s.waived_amount - s.shortfall_amount, 2) as remaining'),
            ]);

        $byUser = [];
        $seenLoan = [];
        foreach ($rows as $row) {
            // one row per loan per month (the earliest, same as LoanService::dueRow)
            if (isset($seenLoan[$row->loan_id]) || (float) $row->remaining <= 0) {
                continue;
            }
            $seenLoan[$row->loan_id] = true;
            $byUser[$row->employee_user_id][] = $row;
        }

        foreach ($byUser as &$list) {
            usort($list, fn ($a, $b) => [self::LOAN_PRIORITY[$a->type] ?? 9, $a->loan_id] <=> [self::LOAN_PRIORITY[$b->type] ?? 9, $b->loan_id]);
        }
        unset($list);

        return $byUser;
    }
}
