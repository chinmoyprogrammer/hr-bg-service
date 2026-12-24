<?php

namespace App\Jobs;

use App\Models\EmployeeOfficialInformation;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class FiscalYearClosingJob extends Job implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;
    protected array $payload;

    public function __construct(array $payload = [])
    {
        $this->payload = $payload;
        $this->connection = 'rabbitmq';
        $this->queue = 'fiscalYearClosing_queue';
    }

    public function handle(): void
    {
        $runDate = Carbon::parse($this->payload['date'] ?? date('Y-m-d'))->startOfDay();
        $previousYear = (int) $runDate->copy()->subYear()->format('Y');
        $newYear = (int) $runDate->format('Y');
        $newYearValidUntil = Carbon::create($newYear, 12, 31)->toDateString();
        $userId = getUserId();

        $employees = EmployeeOfficialInformation::with(['hasLeavePolicy','hasLeavePolicy.hasDetail'])
            ->whereNotNull('leave_policy_id')
            ->when($this->payload['employee_user_ids'] ?? null, fn ($q, $ids) => $q->whereIn('employee_user_id', $ids)) // YearSetupCheckJob: missed ones only
            ->whereNull('deleted_at')
            ->get();
            
        if ($employees->isEmpty()) {
            Log::info('FiscalYearClosingJob: no employees found with leave policy.', ['date' => $runDate->toDateString()]);
            return;
        }
        
        $activeUsers = DB::table('users')->where('status', 1)->whereNull('deleted_at')->pluck('id')->flip();

        DB::transaction(function () use (
            $employees,
            $activeUsers,
            $runDate,
            $previousYear,
            $newYear,
            $newYearValidUntil,
            $userId
        ) {
            foreach ($employees as $employee) {
                $details = optional($employee->hasLeavePolicy)->hasDetail ?? collect();
                // paid leave only for regular staff whose leave start (joining + provisioner days) is on/before 1 Jan;
                // a later start or other type keeps unpaid only until ConfirmProvisionalEmployeesJob confirms them, the next closing, or HR assigns it
                $startsLater = $employee->joining_date
                    && Carbon::parse($employee->joining_date)->addDays((int) $employee->provisioner_days)->gt(Carbon::create($newYear, 1, 1));
                if ($employee->employee_type_id != 69 || $startsLater) { // 69 = regular
                    // zero-day unpaid row only, even when the policy has no unpaid line (hr-admin gives them the same)
                    $details = collect([(object) ['leave_head_id' => 6, 'days' => 0, 'carry_forward' => 0, 'carry_forward_limit' => 0]]); // 6 = unpaid leave
                }
                if ($details->isEmpty()) {
                    continue;
                }

                foreach ($details as $detail) {
                    $achievedThisYear = $detail->days ? (float) $detail->days : 0;

                    $newBalanceData = [
                        'employee_user_id' => $employee->employee_user_id,
                        'leave_head_id' => $detail->leave_head_id,
                        'leave_policy_id' => $employee->leave_policy_id,
                        'forwarded' => 0, // last year's leftover waits for HR's decision (hr-admin YearEndLeaveService)
                        'achived_this_year' => $achievedThisYear,
                        'current_balance' => $achievedThisYear,
                        'used' => 0,
                        'encashed_balance' => 0,
                        'valid_until' => $newYearValidUntil,
                        'fiscal_year' => $newYear,
                        'updated_user_id' => $userId,
                        'updated_at' => date('Y-m-d H:i:s'),
                        'created_user_id' => $userId,
                        'created_at' => date('Y-m-d H:i:s'),
                    ];
                    $newBalanceLookup = array(
                        'employee_user_id' => $employee->employee_user_id,
                        'leave_head_id' => $detail->leave_head_id,
                        'leave_policy_id' => $employee->leave_policy_id,
                        'fiscal_year' => $newYear,
                    );
                    //select if exists then continue else insert
                    $newBalanceExists = DB::table('employee_leave_balances')->where($newBalanceLookup)->exists();
                    if (!$newBalanceExists) {
                        DB::table('employee_leave_balances')->insert($newBalanceData);
                    }

                    $isRegular = $employee->employee_type_id == 69 && !$startsLater;
                    if ($isRegular && isset($activeUsers[$employee->employee_user_id])) {
                        $this->encashAboveLimit($employee, $detail, $previousYear, $runDate, $userId);
                    }
                }
            }
        });
    }

    /**
     * Last year's days above the policy's carry-forward limit can not be forwarded, so they are encashed here:
     * gross / 30 of the run date, in the salary month of the run date. Days within the limit stay on last year's row
     * for HR to forward or encash; days of applications still waiting for approval are left alone.
     * Writes the same records as hr-admin YearEndLeaveService::encash(); keep the two together.
     */
    private function encashAboveLimit($employee, $detail, int $year, Carbon $runDate, $userId): void
    {
        if ($detail->carry_forward != 1 || $detail->encashment != 1 || $detail->leave_head_id == 5) { // 5 = CPL, own ledger
            return;
        }
        $balance = DB::table('employee_leave_balances')
            ->where('employee_user_id', $employee->employee_user_id)
            ->where('leave_head_id', $detail->leave_head_id)
            ->where('fiscal_year', $year)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
        // once per balance row: a re-run must not encash again, not even days HR opened again by an undo
        if (!$balance || DB::table('employee_encashment_log')->where('employee_leave_balance_id', $balance->id)->where('is_auto', 1)->exists()) {
            return;
        }
        $forwarded = (float) DB::table('leave_carry_forwards')->where('from_leave_balance_id', $balance->id)->whereNull('deleted_at')->sum('carried_balance');
        $pending = (float) DB::table('leave_applications')
            ->where('employee_user_id', $employee->employee_user_id)
            ->where('leave_head_id', $detail->leave_head_id)
            ->where('approval_status', 3)
            ->whereBetween('leave_from', ["$year-01-01", "$year-12-31 23:59:59"])
            ->whereNull('deleted_at')->whereNull('deleted_by')
            ->sum('applied_days');
        $keep = max(0, (float) $detail->carry_forward_limit - $forwarded);
        $days = round((float) $balance->current_balance - $pending - $keep, 2);
        if ($days <= 0) {
            return;
        }

        [$perDay, $unit, $multiplier] = $this->dayRate($employee, $detail);
        if ($perDay <= 0) {
            Log::warning('FiscalYearClosingJob: no salary to encash by, days left open', ['employee_user_id' => $employee->employee_user_id, 'days' => $days]);
            return;
        }
        $now = date('Y-m-d H:i:s');
        $amount = round($perDay * $days, 2);
        DB::table('employee_leave_balances')->where('id', $balance->id)->update([
            'current_balance'  => DB::raw('current_balance - ' . $days),
            'encashed_balance' => DB::raw('encashed_balance + ' . $days),
            'updated_user_id'  => $userId,
            'updated_at'       => $now,
        ]);
        $logId = DB::table('employee_encashment_log')->insertGetId([
            'employee_user_id'          => $employee->employee_user_id,
            'employee_leave_balance_id' => $balance->id,
            'encashed_leaves'           => $days,
            'encashed_balance'          => $days,
            'encashment_rate'           => $perDay,
            'encashment_amount'         => $amount,
            'formula'                   => $unit . ' × ' . $days . ($days == 1 ? ' day' : ' days') . ($multiplier != 1.0 ? ' × ' . $multiplier : ''),
            'is_auto'                   => 1,
            'approved_at'               => $now,
            'created_user_id'           => $userId,
            'created_at'                => $now,
        ]);
        $key = 'employee_encashment_log_' . $logId;
        DB::table('employee_encashment_log')->where('id', $logId)->update(['child_data_identifier_key_outgoing' => $key]);
        DB::table('payroll_accrued_allowance_income')->insert([
            'employee_user_id' => $employee->employee_user_id,
            'branch_id'        => $employee->branch_id,
            'department_id'    => $employee->department_id,
            'section_id'       => $employee->section_id,
            'sub_section_id'   => $employee->sub_section_id,
            'amount'           => $amount,
            'type'             => 1, // leave encashment
            'month'            => (int) $runDate->format('n'),
            'year'             => (int) $runDate->format('Y'),
            'date'             => $runDate->toDateString(),
            'is_paid'          => 0,
            'accounts_status'  => 0, // waits until HR sends it to Accounts (Leave Encashment & Forward page)
            'created_user_id'  => $userId,
            'created_at'       => $now,
            'child_data_identifier_key_incoming' => $key,
        ]);
    }

    // [per day, unit text, multiplier] by the policy row; same as hr-admin CompensatoryLeaveLedger::rateOf() with divisor 30
    private function dayRate($employee, $detail): array
    {
        $multiplier = (float) $detail->encashment_basis_rate > 0 ? (float) $detail->encashment_basis_rate / 100 : 1.0;
        $money = fn (float $n) => '৳' . number_format($n, fmod($n, 1.0) == 0.0 ? 0 : 2);
        if ($detail->encashment_method === 'fixed') {
            $rate = (float) $detail->encashment_fixed_rate;
            $unit = $money($rate) . ' per day';
        } elseif ($detail->encashment_method === 'hourly') {
            $rate = (float) $detail->encashment_hourly_rate * (float) $detail->encashment_hours_per_day;
            $unit = $money((float) $detail->encashment_hourly_rate) . ' × ' . (float) $detail->encashment_hours_per_day . ' h';
        } else {
            $isBasic = $detail->encashment_basis === 'basic';
            $salary = (float) ($isBasic ? $employee->basic_salary : $employee->gross_salary);
            $rate = $salary / 30;
            $unit = ($isBasic ? 'Basic ' : 'Gross ') . $money($salary) . ' ÷ 30';
        }

        return [round($rate * $multiplier, 2), $unit, $multiplier];
    }
}
