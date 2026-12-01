<?php

namespace App\Services;

use App\Models\EmployeeAttendance;
use App\Models\EmployeeAttendanceStatusLog;
use App\Models\EmployeeLeaveAchieveLog;
use App\Models\EmployeeLeaveBalance;
use App\Models\LateAttendanceRecord;
use App\Models\LateAttendanceRecordDetail;
use App\Models\LeaveApplicationDetail;
use App\Models\PayrollAccruedAllowanceIncome;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Psy\Readline\Hoa\Console;

use function calculateOtHours;

class AttendanceProcessingService
{
    private int $systemUserId;
    private bool $isManual;
    private bool $isCorrected;
    private string $source;
    private ?string $remarks;
    private bool $isAbsentInFirstHalf;
    private bool $manualOutOnly = false; // manual entry with only out_time → always Incomplete In (10)
    private ?int $leave_application_id;

    public function __construct()
    {
        $this->systemUserId = (int) env('SYSTEM_USER_ID', 566);
        $this->isManual = 0;
        $this->isCorrected = 0;
        $this->source = 'biometric';
        $this->remarks = null;
    }

    /**
     * Process a single employee for a single date.
     *
     * Returns a result DTO-style array with keys:
     *   - attendance: array|null          → row to bulk-insert into employee_attendances
     *   - rowKey: string                  → composite key used to map back the inserted ID
     *   - statusLogs: array               → rows for employee_attendance_status_logs
     *   - payrollAccruedItems: array      → rows for payroll_accrued_allowance_incomes
     *   - leaveAchieveLogs: array         → rows for employee_leave_achieve_logs
     */
    public function process(
        object     $row,
        string     $date,
        ?object    $shift,
        ?object    $publicHoliday,
        ?object    $empHoliday,
        ?Collection $holidayDutyRequisitions,
        ?object    $otRequisition,
        ?Collection $leaveApplicationDetails, // keyed collection of LeaveApplicationDetail for employee
        ?array      $manualPunch = null,
        ?int        $carryOverNightStatus = null, // unused: carry-over dates are now processed as no-punch days
        ?int        $createdUserId = null
    ): array {

        $this->systemUserId = $createdUserId ?? $this->systemUserId;

        Log::info('Attendance processing started for employee:', ['employee_user_id' => $row->employee_user_id, 'date' => $date]);
        $this->isAbsentInFirstHalf = false;
        $this->manualOutOnly = false;
        $this->leave_application_id = null;

        // ── Reset per-call state ────────────────────────────────────────────────
        // This service is bound as a SINGLETON (see AttendanceServiceProvider), so
        // the same instance is reused across every process() call within a queue
        // worker's lifetime — across employees, dates, AND across different job
        // types (ProcessManualDataJob, ProcessTempDataJob). Without an explicit
        // reset here, a prior manual/corrected call's leftover
        // is_manual/is_corrected/source/remarks would leak into the next call
        // whenever $manualPunch is null, causing biometric-sourced attendance rows
        // to be wrongly marked as 'manual'.
        $this->isManual = 0;
        $this->isCorrected = 0;
        $this->source = 'biometric';
        $this->remarks = null;

        // A Special Leave (head 3) leave made from an approved SPL request shows through the request (24 / 32 / 33,
        // see applyApprovedSpecialLeave), not as Leave (8 / 4 / 6); otherwise the request would look not applied.
        $isSplLeaveDay = fn ($detail) => (int) $detail->leave_head_id === 3 && $detail->leave_date == $date;
        if ($leaveApplicationDetails?->contains($isSplLeaveDay)
            && DB::table('employee_special_leaves')->where('employee_user_id', $row->employee_user_id)->where('leave_date', $date)
                ->where('acceptance_status', 1)->whereNull('deleted_at')->exists()) {
            $leaveApplicationDetails = $leaveApplicationDetails->reject($isSplLeaveDay);
        }

        // ── Manual punch override ─────────────────────────────────────────────────
        if ($manualPunch) {
            $outDate = $manualPunch['out_date'] ?? $date;
            $fakeTemps = collect();
            if (!empty($manualPunch['in_time'])) {
                $fakeTemps->push((object)[
                    'punch_datetime' => date('Y-m-d',strtotime($date)) . ' ' . $manualPunch['in_time'],
                ]);
            }
            if (!empty($manualPunch['out_time'])) {
                $fakeTemps->push((object)[
                    'punch_datetime' => date('Y-m-d',strtotime($outDate)) . ' ' . $manualPunch['out_time'],
                ]);
            }
            $row->employeeAttendanceTemps = $fakeTemps;
            $this->isManual = $manualPunch['is_manual'] ?? 0;
            $this->isCorrected = $manualPunch['is_corrected'] ?? 0;
            $this->source = 'manual';
            $this->remarks = $manualPunch['remarks'] ?? null;
        }

        Log::warning('tempAtt:', ['tempAtt employeeAttendanceTemps:'=>$row->employeeAttendanceTemps]);

        $now = date('Y-m-d H:i:s');

        $result = [
            'attendance'          => null,
            'rowKey'              => '',
            'statusLogs'          => [],
            'payrollAccruedItems' => [],
            'leaveAchieveLogs'    => [],
            'skip'                => false,
        ];
        Log::warning('shift:', ['employee shift object'=>$shift]);

        if ($row->joining_date && strtotime($date) < strtotime($row->joining_date)) {
            Log::warning('Attendance processing skipped because employee joined after this date.', [
                'employee_user_id' => $row->employee_user_id ?? null,
                'emp_code' => $row->emp_code ?? null,
                'date' => $date,
            ]);
            $result['skip'] = true;
            return $result;
        }

        if (!$shift) {
            Log::warning('Attendance processing skipped because shift was not found.', [
                'employee_user_id' => $row->employee_user_id ?? null,
                'emp_code' => $row->emp_code ?? null,
                'date' => $date,
                'shift_id' => $shift->id ?? null,
            ]);
            $result['skip'] = true;
            return $result;
        }

        $statusesForLog     = [];
        $has_halfday_leave  = false;

        // ── Determine whether employee has an approved OT requisition on this date ──
        $hasOtRequisition = $otRequisition
            && $otRequisition->where('ot_date_from', '>=', $date)
                ->where('employee_user_id', $row->employee_user_id)
                ->where('ot_date_to', '<=', $date)
                ->exists();

        // ── Resolve first / last punches for this date ────────────────────────────
        // NOTE: The previous day's out-punch back-fill (overnight / night-shift
        // cross-day checkout) is NO LONGER handled here. It now runs as a dedicated
        // pre-pass in PreviousDayOutPunchUpdateService, before this service is called.
        // This service only ever handles a single day's own attendance.
        [$first, $last, $lastBeforeCutoff] = $this->resolveFirstLastPunch($row, $date, $shift);
        Log::info('first after resolveFirstLastPunch:', ['first'=>$first, 'last'=>$last, 'lastBeforeCutoff'=>$lastBeforeCutoff]);

        // ── Manual/corrected entries: bypass the cutoff-window heuristic ──────────
        // resolveFirstLastPunch() exists to disambiguate NOISY multi-punch biometric
        // data by time-of-day. A manual/correction submission already states exactly
        // which timestamp is in_time and which is out_time — running that heuristic
        // over it is not just unnecessary, it actively misclassifies an overnight
        // out_time (early-morning time-of-day) as a "before cutoff" punch belonging
        // to some other day, silently dropping the submitted checkout. Rebuild
        // first/last directly from the submission instead, for both shift types.
        if ($manualPunch) {
            [$first, $last, $lastBeforeCutoff] = $this->resolveManualFirstLast($manualPunch, $date);
            Log::info('first/last overridden from manual submission:', ['first'=>$first, 'last'=>$last]);
        }

        // ── No punches at all: absent / leave / holiday ───────────────────────────
        if (!$first) {
            // A date whose only punch was consumed by PreviousDayOutPunchUpdateService as
            // the previous day's night checkout is treated like any no-punch day (Absent /
            // leave / holiday). The 12/13 already sits on the previous day's row.
            Log::info('AttendanceProcessingService treating as absent: no first punch after cutoff', [
                'employee_user_id' => $row->employee_user_id ?? null,
                'emp_code' => $row->emp_code ?? null,
                'date' => $date,
                'last_before_cutoff' => $lastBeforeCutoff->punch_datetime ?? null,
                'is_overnight' => (int) ($shift->is_overnight ?? 0),
            ]);
            $statusesForLog = $this->resolveAbsentStatuses(
                $date, $leaveApplicationDetails, $publicHoliday, $empHoliday
            );

            //Log::warning('Debug Status Logs:', ['statusesForLog'=>$statusesForLog]);
            
            //Log::warning('leave_application_id:', ['leave_application_id'=>$this->leave_application_id]);


            $result['statusLogs'] = $this->buildStatusLogRows(
                $row->employee_user_id, $date, $now, $statusesForLog
            );
            Log::info('after buildStatusLogRows:', ['statusLogs'=>$result['statusLogs']]);
            // Still build a bare attendance row so the date is recorded
            $result['attendance'] = $this->buildAttendanceRow(
                $row, $date, $shift, null, null, null, false, $publicHoliday, $empHoliday, 0, $now
            );
            Log::info('after buildAttendanceRow:', ['attendance'=>$result['attendance']]);
            $result['rowKey'] = $this->makeRowKey($row->emp_code, $row->employee_user_id, $date, null, null, $now);
            Log::info('after makeRowKey:', ['rowKey'=>$result['rowKey']]);
            //Log::warning('Debug attendance:', ['attendance'=>$result['attendance']]);
            return $result;
        }
        


        // ── Overnight shift: resolve out-date / out-time or delegate to next day ──
        [$outDate, $outTime] = $this->resolveOutDateTime($row, $date, $shift, $first, $last);
        if ($manualPunch) {
            // Manual/corrected entries already carry an explicit last punch — never
            // defer it to "resolved on next day" the way the biometric cron flow does.
            $outDate = $last ? Carbon::parse($last->punch_datetime)->format('Y-m-d') : null;
        }
        Log::warning('before overnight shift', [$result]);
        if($this->isManual==1 || $this->isCorrected==1){
            $this->handleOvernightCheckoutForNormalShiftManualOrCurrection($row,$date,$outDate,$shift,$first,$last,$statusesForLog,
            $result,$now);
            Log::info('after handleOvernightCheckoutForNormalShift check', [$result]);
        }
        

        // ── Night shift cross-day checkout update ─────────────────────────────────
        // Removed: the previous-day checkout update + current-day skip for night
        // shifts is now performed by PreviousDayOutPunchUpdateService (pre-pass).
        // The caller skips such dates via the skip-keys returned by that service.
        Log::warning('after overnight shift', [$result]);
        // ── Shift defaults ────────────────────────────────────────────────────────
        $shiftStart = $shift->clock_in      ?? '09:00:00';
        $shiftEnd   = $shift->clock_out     ?? '18:00:00';
        //$graceParts = explode(':', $shift->shift_grace_time ?? '00:00:00');
        // $grace = ($graceParts[0] * 60) + $graceParts[1];
        $grace = intval($shift->shift_grace_time);
        $workingHours = $this->calculateWorkingHours($first, $last, $shift);
        $inTime  = $first ? Carbon::parse($first->punch_datetime)->format('H:i:s') : null;
        $outTime = $last  ? Carbon::parse($last->punch_datetime)->format('H:i:s')  : null;
        $outDate = $last  ? Carbon::parse($last->punch_datetime)->format('Y-m-d')  : null;

        //dd('--->>>>',$first, $last, $lastBeforeCutoff,'<<<<----');
        Log::info('first after resolveFirstLastPunch:', ['first'=>$first, 'last'=>$last, 'lastBeforeCutoff'=>$lastBeforeCutoff]);
        $this->applyHolidayDutyStatuses(
            $row, $date, $publicHoliday, $empHoliday, $holidayDutyRequisitions,
            $statusesForLog, $result, $now, $first
        );

        $this->applyIncompleteInOutStatus($date, $shift, $first, $last, $statusesForLog);

        // Half-day leave day: the leave covers one half, only the other half is judged (never 0/15)
        $halfDayLeaveDone = $this->applyHalfDayLeaveStatus(
            $row, $date, $shift, $first, $last, $shiftStart, $shiftEnd, $grace, $now, $leaveApplicationDetails, $statusesForLog
        );

        if (!$halfDayLeaveDone) {
            $this->applyEarlyOutStatus($row, $date, $shift, $last, $shiftEnd, $statusesForLog);

            $has_halfday_leave = $this->applyFirstHalfDayStatus(
                $date, $shift, $first, $last, $leaveApplicationDetails, $statusesForLog
            );

            $this->applySecondHalfDayStatus(
                $date, $shift, $first, $last, $leaveApplicationDetails, $has_halfday_leave, $statusesForLog,
                $row->hasEarlyOutRequests ?? null
            );

            // ── Attendance statuses ───
            $this->applyPresentOrLateStatus(
                $row, $date, $shift, $first, $last, $shiftStart, $grace, $now, $statusesForLog
            );

            $this->applyBothHalfDayAbsentStatus(
                $date, $shift, $first, $last, $statusesForLog
            );

            // single punch on a working day: I/I (10) → 1st half absent (3), I/O (11) → 2nd half absent (5)
            if (!$publicHoliday && !$empHoliday) {
                if (in_array(10, $statusesForLog, true) && !in_array(3, $statusesForLog, true)) {
                    $statusesForLog[] = 3;
                }
                // while today's shift is still running the employee may punch out yet, so I/O shows alone;
                // the 2nd-half absent comes on the first run after shift end (a past date always gets it,
                // since yesterday is reprocessed only once, just after midnight)
                $shiftEndAt = strtotime($date . ' ' . $shiftEnd . (!empty($shift->is_overnight) ? ' +1 day' : ''));
                $shiftOver  = $date < date('Y-m-d', strtotime($now)) || strtotime($now) >= $shiftEndAt;
                if ($shiftOver && in_array(11, $statusesForLog, true) && !in_array(5, $statusesForLog, true)) {
                    $statusesForLog[] = 5;
                }
            }
        }

        // ── OT calculation ────
        $transferedToOTStatus = false;
        /* $transferedToOTStatus = ($first && $last)
            ? calculateOtHours($row, $otRequisition, $hasOtRequisition, $shift, $first, $last, $this->systemUserId)
            : false; */

        // ── Join date flag ────────────────────────────────────────────────────────
        $isJoin = ($date === $row->joining_date) ? 1 : 0;

        [$inTime, $outDate, $outTime] = $this->normalizeAttendanceTimes(
            $date,
            $inTime,
            $outDate,
            $outTime,
            $statusesForLog
        );

        $rowKey = $this->makeRowKey($row->emp_code, $row->employee_user_id, $date, $inTime, $outTime, $now);

        // ── Assemble result ───────────────────────────────────────────────────────
        Log::info('before assemble result', [$row, $date, $shift, $inTime, $outDate, $outTime,
            $transferedToOTStatus, $publicHoliday, $empHoliday, $isJoin, $now, $workingHours]);
        $result['rowKey']    = $rowKey;
        $result['attendance'] = $this->buildAttendanceRow(
            $row, $date, $shift, $inTime, $outDate, $outTime,
            $transferedToOTStatus, $publicHoliday, $empHoliday, $isJoin, $now, $workingHours
        );
        $result['statusLogs'] = $this->buildStatusLogRows(
            $row->employee_user_id, $date, $now, $statusesForLog
        );


        //..... Deactivate user if mentioned in the separation application [start]

        if(strtotime(date('Y-m-d').' '.$shift->clock_out) <= strtotime($now) && $last != null)
        {
        
            //.. find the separation application
            $separationApplication = $row->hasSeparationApplication?->where('action_type', 'after_checkout')->first();
            if ($separationApplication?->action_type === 'after_checkout') {
                $separationApplicationInsertData = [
                    'status' => 0,
                    'login_eligibility' => 0,
                ];
                \App\Models\User::where('employee_user_id', $row->employee_user_id)->update($separationApplicationInsertData);
                // update the separation application status
                $separationApplication->update([
                    'status' => 'Approved',
                    'approval_status' => 1,
                    'approve_reject_date' => date('Y-m-d'),
                    'employee_status_updated' => 1,
                ]);
                // deactivate the employee from ZKBio
                deactivateEmployeeFromDevice($row->emp_code_old == 0 ? $row->emp_code_old : $row->emp_code);
            }
        }

        //..... Deactivate user if mentioned in the separation application [end]
        

        return $result;
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // Private helpers
    // ═══════════════════════════════════════════════════════════════════════════

    private function resolveFirstLastPunch(object $row, string $date, ?object $shift): array
    {
        Log::warning('resolveFirstLastPunch:9999', ['resolveFirstLastPunch'=>$row]);
        if (!$shift || $row->employeeAttendanceTemps->isEmpty()) {
            return [null, null, null];
        }
Log::warning('resolveFirstLastPunch 1 :', ['resolveFirstLastPunch'=>$row]);
        // Build a window for the check-in period
        $start = Carbon::parse($date.' '.$shift->start_check_in_time);
        $end   = Carbon::parse($date.' '.$shift->end_check_in_time);
Log::warning('resolveFirstLastPunch 2 :', ['resolveFirstLastPunch'=>$row]);
        // Split punches by a fixed 05:00 cutoff:
        // - keep punches at/after 05:00:00 for normal first/last selection
        // - from 00:00:00 to 04:59:59 keep only the latest one
        // Scope to punches physically dated $date. employeeAttendanceTemps can span
        // the whole batch date range (multi-day cron runs), and without this filter
        // the before/after-cutoff split below only checks time-of-day — a stray
        // early-morning punch from an UNRELATED date in that range could then be
        // misread as "yesterday's overnight checkout" and wrongly grant night
        // allowance for a day the employee never actually worked past midnight on.
        $temps = $row->employeeAttendanceTemps
            ->unique('punch_datetime')
            ->sortBy('punch_datetime')
            ->values()
            ->filter(function ($t) use ($date) {
                return Carbon::parse($t->punch_datetime)->format('Y-m-d') === $date;
            })
            ->values();

        if ($temps->isEmpty())
        {
            return [null, null, null];
        }

         Log::warning('resolveFirstLastPunch 3 :', ['resolveFirstLastPunch'=>$row]);

        $cutoffTime = $shift->start_check_in_time;

        $beforeCutoff = $temps->filter(function ($t) use ($cutoffTime) {
            return Carbon::parse($t->punch_datetime)->format('H:i:s') < $cutoffTime;
        })->values();
Log::warning('resolveFirstLastPunch 4 :', ['resolveFirstLastPunch'=>$row]);
        $afterCutoff = $temps->filter(function ($t) use ($cutoffTime) {
            return Carbon::parse($t->punch_datetime)->format('H:i:s') >= $cutoffTime;
        })->values();
Log::warning('resolveFirstLastPunch 5 :', ['resolveFirstLastPunch'=>$row]);
        $checkInWindowPunches = $afterCutoff->filter(function ($t) use ($start, $end) {
            $punchTime = Carbon::parse($t->punch_datetime);
            return $punchTime->betweenIncluded($start, $end);
        })->values();

        $afterCheckInWindowPunches = $afterCutoff->reject(function ($t) use ($start, $end) {
            $punchTime = Carbon::parse($t->punch_datetime);
            return $punchTime->betweenIncluded($start, $end);
        })->values();

        $cleanedAfterCutoff = collect();
        if ($checkInWindowPunches->isNotEmpty()) {
            $cleanedAfterCutoff->push($checkInWindowPunches->first());
        }
        $cleanedAfterCutoff = $cleanedAfterCutoff
            ->concat($afterCheckInWindowPunches)
            ->values();

        $lastBeforeCutoff = $beforeCutoff->last();
        $first = $cleanedAfterCutoff->first();
        $last = $cleanedAfterCutoff->last();
Log::warning('resolveFirstLastPunch 6 :', ['resolveFirstLastPunch'=>$row]);
        if (!$first && $lastBeforeCutoff) {
            $first = null;
            $last = null;
        }
Log::warning('resolveFirstLastPunch 7 :', ['resolveFirstLastPunch'=>$row]);
        if ($first && $last) {
            $firstTrimmed = Carbon::parse((string) $first->punch_datetime)->startOfMinute();
            $lastTrimmed = Carbon::parse((string) $last->punch_datetime)->startOfMinute();
            if ($firstTrimmed->eq($lastTrimmed)) {
                $last = null;
            }
        }
Log::warning('resolveFirstLastPunch 8 :', [$first , $last]);


        if ($first && $last && strtotime($date.' '.$shift->clock_in.'+ 10 minutes') >= strtotime($last->punch_datetime)) {
            $last = null;
        }


        // $cleanedTemps = $afterCutoff;
        // if ($lastBeforeCutoff) {
        //     $cleanedTemps = $cleanedTemps->push($lastBeforeCutoff);
        // }
        // $row->employeeAttendanceTemps = $cleanedTemps
        //     ->unique('punch_datetime')
        //     ->sortBy('punch_datetime')
        //     ->values();



        Log::warning('In Out times with cutoff time', ['payload' => [$first, $last,$lastBeforeCutoff]]);

        return [$first, $last,$lastBeforeCutoff];
    }

    /**
     * Build first/last punch objects directly from a manual/correction submission,
     * bypassing the cutoff-window heuristic entirely. Both in_time and out_time
     * (with its own out_date, which may be the next calendar day for an overnight
     * checkout) are already explicit — no ambiguity to resolve.
     */
    private function resolveManualFirstLast(array $manualPunch, string $date): array
    {
        $first = !empty($manualPunch['in_time'])
            ? (object) ['punch_datetime' => date('Y-m-d',strtotime($date)) . ' ' . $manualPunch['in_time']]
            : null;

        $outDate = $manualPunch['out_date'] ?? $date;
        $last = !empty($manualPunch['out_time'])
            ? (object) ['punch_datetime' => date('Y-m-d',strtotime($outDate)) . ' ' . $manualPunch['out_time']]
            : null;

        // out-only manual entry (Incomplete In) = a single punch, same as a lone biometric punch;
        // otherwise $first is null and the day is wrongly rebuilt as a no-punch (absent) day
        if (!$first && $last) {
            [$first, $last] = [$last, null];
            $this->manualOutOnly = true; // keep it an out punch even when its time is in the morning
        }

        return [$first, $last, null];
    }

    private function resolveAbsentStatuses(
        string      $date,
        ?Collection $leaveApplicationDetails,
        ?object     $publicHoliday,
        ?object     $empHoliday
    ): array {
        if ($leaveApplicationDetails && $leaveApplicationDetails->where('first_second_half', 8)->contains('leave_date', $date)) {
            $this->leave_application_id = $leaveApplicationDetails->where('first_second_half', 8)->where('leave_date', $date)->first()->leave_application_id;
            return [8];// Full-day approved leave
        }

        if ($publicHoliday) {
            return [9]; // Public Holiday Absent
        }

        if ($empHoliday) {
            return [17]; // Weekend / employee-specific holiday absent
        }

        // ── Half-day combinations (employee has NO punches on this day) ──
        if ($leaveApplicationDetails) {
            $hasFirstHalfLeave  = $leaveApplicationDetails->where('first_second_half', 4)->contains('leave_date', $date);
            $hasSecondHalfLeave = $leaveApplicationDetails->where('first_second_half', 6)->contains('leave_date', $date);

            $firstLeaveRow  = $leaveApplicationDetails->where('first_second_half', 4)->where('leave_date', $date)->first();
            $secondLeaveRow = $leaveApplicationDetails->where('first_second_half', 6)->where('leave_date', $date)->first();

            // Case 1: First-half leave (4) + second-half absent (5)
            if ($hasFirstHalfLeave && !$hasSecondHalfLeave) {
                $this->leave_application_id = $firstLeaveRow?->leave_application_id;
                return [4, 5];
            }

            // Case 2: Second-half leave (6) + first-half absent (3)
            if (!$hasFirstHalfLeave && $hasSecondHalfLeave) {
                $this->leave_application_id = $secondLeaveRow?->leave_application_id;
                return [3, 6];
            }

            // Case 3: Both halves approved leave (should be rare, 8 covers most, but safe-guard)
            if ($hasFirstHalfLeave && $hasSecondHalfLeave) {
                $this->leave_application_id = $firstLeaveRow?->leave_application_id ?? $secondLeaveRow?->leave_application_id;
                return [4, 6];
            }
        }

        return [0]; // Absent
    }

    /*
    * handleOvernightCheckoutForNormalShiftManualOrCurrection
    * Manual/corrected entry whose checkout crosses into the next calendar day.
    * Single-day shift (is_overnight=0)  -> status 13 (Over Night Duty) + night allowance.
    * Two-day/overnight shift (is_overnight=1) -> status 12 (Night Duty checkout), no
    * extra allowance — it's scheduled duty, not overtime (mirrors
    * PreviousDayOutPunchUpdateService's cron-flow behavior for the same distinction).
    */
    private function handleOvernightCheckoutForNormalShiftManualOrCurrection(
        object $row,
        string $date,
        ?string $outDate,
        ?object $shift,
        ?object $first,
        ?object $last,
        array &$statusesForLog,
        array &$result,
        string $now
    ): bool {
        if (
            ($this->isManual == 0 && $this->isCorrected == 0) ||
            !$first ||
            !$last ||
            !$outDate ||
            !$shift ||
            !$first->punch_datetime ||
            (strtotime($outDate . ' ' . $shift->start_check_in_time) <= strtotime($last->punch_datetime))
        ) {
            return false;
        }

        $isOvernightShift = (int) ($shift->is_overnight ?? 0) === 1;
        $carryOverStatus  = $isOvernightShift ? 12 : 13; // Night Duty (checkout) vs Over Night Duty

        Log::info('handleOvernightCheckoutForNormalShiftManualOrCurrection', [
            'is_overnight_shift' => $isOvernightShift,
            'carry_over_status'  => $carryOverStatus,
        ]);

        if (!in_array($carryOverStatus, $statusesForLog, true)) {
            $statusesForLog[] = $carryOverStatus;
        }

        if (!$isOvernightShift) {
            $result['payrollAccruedItems'][] = [
                'employee_user_id'       => $row->employee_user_id,
                'branch_id'              => $row->branch_id,
                'department_id'          => $row->department_id,
                'section_id'             => $row->section_id,
                'sub_section_id'         => $row->sub_section_id,
                'employee_attendance_id' => null,
                'amount'                 => ($row->gross_salary / date('t')) * 1,
                'type'                   => 6, // Night Duty Allowance
                'month'                  => date('m'),
                'year'                   => date('Y'),
                'date'                   => $date,
                'created_user_id'        => $this->systemUserId,
                'created_at'             => $now,
            ];
        }

        return true;
    }

    private function resolveOutDateTime(
        object $row, string $date, ?object $shift, ?object $first, ?object $last
    ): array {
        if (
            $first && $shift && $shift->is_overnight == 1 &&
            strtotime($date . ' ' . $shift->start_check_in_time) <= strtotime($first->punch_datetime)
        ) {
            return [null, null]; // Will be resolved on next day
        }

        $outDate = $last ? Carbon::parse($last->punch_datetime)->format('Y-m-d') : null;
        $outTime = $last ? Carbon::parse($last->punch_datetime)->format('H:i:s') : null;

        return [$outDate, $outTime];
    }

    private function calculateWorkingHours(?object $first, ?object $last, ?object $shift): float
    {
        if (!$first || !$last) {
            return 0;
        }
 
        // punch_datetime is always a string at this point (normalised in resolveFirstLastPunch)
        $firstCarbon = Carbon::parse((string) $first->punch_datetime);
        $lastCarbon  = Carbon::parse((string) $last->punch_datetime);
        $hours       = $firstCarbon->diffInHours($lastCarbon);
 
        if ($shift && $hours >= 4 && !empty($shift->lunch_meal_time)) {
            $parts = explode(':', $shift->lunch_meal_time . ':0');
            $h = (int) ($parts[0] ?? 0);
            $m = (int) ($parts[1] ?? 0);
            $hours -= ($h + ($m / 60));
        }
 
        return max(0, $hours);
    }

    private function applyPresentOrLateStatus(
        object $row, string $date, ?object $shift, ?object $first, ?object $last,
        string $shiftStart, int $grace, string $now, array &$statusesForLog
    ): void {
        if (!$first || !$shift) {
            return;
        }

        // whole minutes only: a device punch at 09:00:35 is 09:00, the same as the screen and the old ERP show
        $punchTime   = strtotime(date('Y-m-d H:i:00', strtotime($first->punch_datetime)));
        if($this->isAbsentInFirstHalf){
            $secondHalfStart = $shift->second_half_day ?? date('H:i:s', strtotime($shift->first_half_day . ' + 1.5 hours'));
            $graceEnd    = strtotime($date . ' ' . $secondHalfStart . " +$grace minutes");
            $checkInStart = strtotime($date . ' ' . $shift->end);
        }else{
            $graceEnd    = strtotime($date . ' ' . $shiftStart . " +$grace minutes");
            $checkInStart = strtotime($date . ' ' . $shift->start_check_in_time);
        }

        //Log::warning('graceEnd:', ['grace'=>$grace,'shiftStart'=>$shiftStart,'date'=>$date,'graceEnd'=>$graceEnd, 'checkInStart'=>$checkInStart, 'punchTime'=>$punchTime]);

        if ($punchTime > 0) {
            $statusesForLog[] = 1; // Present
        }

        // In-punch missing (Incomplete In → status 10 is set by applyIncompleteInOutStatus,
        // which runs before this): $first is actually the out-punch, so there is no valid
        // check-in time to judge lateness. Keep Present, but skip Late + late deduction.
        if (in_array(10, $statusesForLog, true)) {
            Log::info('AttendanceProcessingService skipped Late: Incomplete In (status 10), keep Present', [
                'employee_user_id' => $row->employee_user_id ?? null,
                'date' => $date,
                'first_punch' => $first->punch_datetime ?? null,
                'last_punch' => $last->punch_datetime ?? null,
                'statuses_for_log' => $statusesForLog,
            ]);
            return;
        }

        if ($punchTime > $graceEnd) {
            $statusesForLog[] = 2; //Late
            Log::info('AttendanceProcessingService marked Late', [
                'employee_user_id' => $row->employee_user_id ?? null,
                'date' => $date,
                'first_punch' => $first->punch_datetime ?? null,
                'grace_end' => date('Y-m-d H:i:s', $graceEnd),
            ]);
            $this->processLateDeduction($row, $date, $shift, $first, $last, $now);
        }
    }

    private function processLateDeduction(
        object $row, string $date, ?object $shift, object $first, ?object $last, string $now
    ): void {
        $lateDeductionPolicy = $row->hasLateDeductionPolicy;
        if (!$lateDeductionPolicy) {
            return;
        }
        /* Log::info('lateDeductionPolicy:', [
            'deduction_basis'=>$lateDeductionPolicy->deduction_basis, 
            'check_exist'=>empty($row->lateDays),
            'count'=>$row->lateDays->count(),
            'max_late' => $lateDeductionPolicy->max_late_days + 1,
            $lateDeductionPolicy->deduction_basis === 'Day',
            !empty($row->lateDays),
            $row->lateDays->count() % ($lateDeductionPolicy->max_late_days + 1)===0
        ]); */

        Log::info('lateDeductionPolicy:', [
            'deduction_basis'=>$lateDeductionPolicy->deduction_basis, 
            'check_exist'=>empty($row->lateDays),
            'count'=>$row->lateDays->count(),
            'max_late' => $lateDeductionPolicy->max_late_days + 1,
            'data' => $row->lateDays,
            'row' => $row
        ]);
        $totalLateDays = $row->lateDays->count() + 1;

        if ($lateDeductionPolicy->deduction_basis === 'Day' && !empty($row->lateDays) && $totalLateDays > $lateDeductionPolicy->max_late_days)
        {
            $employee_user_id = $row->employee_user_id;
            /* Log::info('lateDeductionPolicy:', [
                'deduction_basis'=>$lateDeductionPolicy->deduction_basis, 
                'check_exist'=>empty($row->lateDays),
                'count'=>$row->lateDays->count(),
                'max_late' => $lateDeductionPolicy->max_late_days + 1,
                'data' => $row->lateDays
            ]); */
            //Log::info('processLateDeduction:', [$row, $date, $shift, $first, $now]);
            // Purge existing month records and rebuild from scratch
            $recordIds = LateAttendanceRecord::where('employee_user_id', $row->employee_user_id)
                ->where('month', date('m', strtotime($date)))
                ->where('year', date('Y', strtotime($date)))
                ->pluck('id');

            if ($recordIds->isNotEmpty()) {
                LateAttendanceRecordDetail::whereIn('late_attendance_record_id', $recordIds)->delete();
                LateAttendanceRecord::whereIn('id', $recordIds)->delete();
            }

            

            $lateCount = $totalLateDays;
            $cycle     = $lateDeductionPolicy->max_late_days + 1;
            $rowsToInsert = intdiv($lateCount, $cycle);

            for ($i = 0; $i < $rowsToInsert; $i++) {
                $lateRecordArr = [
                    'employee_user_id' => $employee_user_id,
                    'month'            => date('m', strtotime($date)),
                    'year'             => date('Y', strtotime($date)),
                    'created_user_id'  => $this->systemUserId,
                    'created_at'       => $now,
                    'shift_id'         => $shift->id,
                    'late_deduction_policy_id' => $lateDeductionPolicy->id,
                    'late_days'        => 5,
                    'late_minutes'     => 0,
                ];
                $lateRecord   = LateAttendanceRecord::create($lateRecordArr);
                $totalSeconds = 0;

                //Log::info("loop_".$i, ['employee_user_id'=>$row->employee_user_id, 'lateRecordArr'=>$lateRecordArr, 'lateRecord'=>$lateRecord]);

                for ($j = 0; $j < $cycle && ($i * $cycle + $j) < $totalLateDays; $j++) {
                    $lateDay = $row->lateDays->sortBy('attendance_date')->values()[$i * $cycle + $j] ?? null;
                    if (!$lateDay) {
                        continue;
                    }
                    //Log::info("loop_inside: ".$i, ['employee_user_id'=>$row->employee_user_id, 'lateDay'=>$lateDay, 'attendance'=>$lateDay ?? null]);
                    $attendance = $lateDay->attendance ?? null;
                    if (!$attendance) {
                        continue;
                    }
                    //Log::info("loop_inside: if all pass: ".$i, ['employee_user_id'=>$row->employee_user_id, 'lateDay'=>$lateDay]);
                    $shiftId = $attendance->shift_id ?? $shift->id;
                    $shiftStartTime = $attendance->shift_start_time ?? '09:00:00';
                    $punchInTime = $attendance->in_time ?? null;
                    $punchOutTime = $attendance->out_time ?? null;
                    
                    $shiftCheckinTime = Carbon::parse($date . ' ' . $shiftStartTime);
                    $lateSeconds      = Carbon::parse($punchInTime)->diffInSeconds($shiftCheckinTime);
                    $totalSeconds    += $lateSeconds;

                    LateAttendanceRecordDetail::create([
                        'late_attendance_record_id' => $lateRecord->id,
                        'date'                      => $lateDay->attendance_date,
                        'late_seconds'              => $lateSeconds,
                        'shift_id'                  => $shiftId,
                        'in_time'                   => $punchInTime,
                        'out_time'                  => $punchOutTime,
                        'created_at'                => $now,
                        'year'                      => date('Y', strtotime($date)),
                        'month'                     => date('m', strtotime($date)),
                    ]);  
                }
                LateAttendanceRecord::where('id', $lateRecord->id)
                    ->update(['late_minutes' => $totalSeconds / 60]);
            }
        }
    }

    private function applyHolidayDutyStatuses(
        object $row, string $date,
        ?object $publicHoliday, ?object $empHoliday,
        Collection $holidayDutyRequisitions,
        array &$statusesForLog, array &$result,
        string $now, ?object $first
    ): void {
        $anyHoliday = $publicHoliday || $empHoliday;
        if(!$anyHoliday){
            return;
        }
        Log::warning('anyHoliday: = >'.$anyHoliday.'<');
        if ($anyHoliday && $first && $row->employeeAttendanceTemps->count() > 0) {
            $statusesForLog[] = $empHoliday ? 20 : 21; // Weekend Duty / Public Holiday Duty
            $statusesForLog[] = 14;                     // Holiday Duty
        }

        $dutyOnDate = $holidayDutyRequisitions->where('duty_date', $date);

        Log::warning('Holiday Duty:', ['dutyOnDate'=>$dutyOnDate]);

        $hasApprovedRequisition = optional($dutyOnDate)
            ->where('employee_user_id', $row->employee_user_id)
            ->where('duty_date', $date)
            ->isNotEmpty() ?? false;

        // only this employee's own approved requisition authorizes the duty; another employee's
        // requisition on the same date must not grant this one compensatory leave
        if (!$hasApprovedRequisition) {
            $statusesForLog[] = 19; // Unauthorized
            return;
        }

        // Grant compensatory leave: one day per duty day, in the duty date's fiscal year (not the processing year).
        // A recalculation first takes back the deleted days' open achieve logs (current_balance and achived_this_year).
        // A day already used (taken as leave, held for or paid by encashment) survives the recalculation, so it is
        // the one CPL day of this date: grant nothing again (the festival allowance below is still re-added).
        $alreadyEarned = EmployeeLeaveAchieveLog::where('employee_user_id', $row->employee_user_id)
            ->where('leave_head_id', 5)
            ->where('earned_date', $date)
            ->whereNull('deleted_at')
            ->exists();
        $balanceStat = null;
        if (!$alreadyEarned) {
            $fiscalYear = date('Y', strtotime($date));
            // same row the leave apply looks up (LeaveController::findLeaveBalance): the employee's current policy,
            // not deleted. A hard-coded policy 4 here gave "Leave balance not found" on CPL apply.
            $employeeLeaveBalance = EmployeeLeaveBalance::where('employee_user_id', $row->employee_user_id)
                ->where('leave_head_id', 5)
                ->where('leave_policy_id', $row->leave_policy_id)
                ->where('fiscal_year', $fiscalYear)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->first();

            if(!$employeeLeaveBalance){
                // keep the new row: its id goes on the leave achieve log (NOT NULL) and gives status 18
                $employeeLeaveBalance = EmployeeLeaveBalance::create([
                    'employee_user_id'=>$row->employee_user_id,
                    'leave_head_id'=>5,
                    'leave_policy_id'=>$row->leave_policy_id,
                    'fiscal_year'=> $fiscalYear,
                    'valid_until'=> "$fiscalYear-12-31", // like every other head's row
                    'created_user_id'=> $this->systemUserId,
                    'achived_this_year'=>1,
                    'current_balance'=>1
                ]);
            }else{
                $employeeLeaveBalance->increment('achived_this_year', 1, [
                    'current_balance' => DB::raw('current_balance + 1'),
                ]);
            }

            $balanceStat = $employeeLeaveBalance;

            $validityDays   = optional(
                $row->hasLeavePolicyDetail->where('leave_head_id', 5)->first()
            )->leave_avail_validity_days ?? 0;
            // 0 = no limit (the column is NOT NULL); date + 0 would expire the day on the day it is earned
            $leaveValidity  = $validityDays > 0 ? date('Y-m-d', strtotime($date . " +$validityDays days")) : '9999-12-31';
            $holidayName    = trim((string) (($publicHoliday ?? $empHoliday)->name ?? ''));

            $result['leaveAchieveLogs'][] = [
                'leave_head_id'             => 5,
                'earned_date'               => $date,
                'reason'                    => ($holidayName !== '' ? $holidayName : 'Holiday') . ' duty',
                'validity_date'             => $leaveValidity,
                'employee_attendance_id'    => null, // filled after bulk insert
                'leave_count'               => 1,
                'leave_final_destination'   => 0, // open: not yet taken as leave or encashed
                'created_user_id'           => $this->systemUserId,
                'created_at'                => $now,
                'employee_user_id'          => $row->employee_user_id,
                'employee_leave_balance_id' => $balanceStat?->id,
            ];
        } // !$alreadyEarned

        // Festival holiday duty: 1 day's pay on top of the CPL above (other holiday types earn CPL only).
        // holiday_types has one festival_holiday row per year (10 = 2026, 40 = 2027 ...), so match by title.
        // Only reached on approved duty days, so no cache (the service is a singleton in a long-running worker).
        if ($publicHoliday && DB::table('holiday_types')->where('id', $publicHoliday->holiday_type_id)->where('title', 'festival_holiday')->exists()) {
            $result['payrollAccruedItems'][] = [
                'employee_user_id'       => $row->employee_user_id,
                'branch_id'              => $row->branch_id,
                'department_id'          => $row->department_id,
                'section_id'             => $row->section_id,
                'sub_section_id'         => $row->sub_section_id,
                'employee_attendance_id' => null,
                // one day's gross, in the duty date's month (not the month the job runs)
                'amount'                 => round($row->gross_salary / date('t', strtotime($date)), 2),
                'type'                   => 8, // Festival Duty Allowance
                'month'                  => date('m', strtotime($date)),
                'year'                   => date('Y', strtotime($date)),
                'date'                   => $date,
                'created_user_id'        => $this->systemUserId,
                'created_at'             => $now,
            ];
        }

        if ($balanceStat || $alreadyEarned) {
            $statusesForLog[] = 18; // Compensation Leave Earned
        }
    }

    private function applyIncompleteInOutStatus(
        string $date, ?object $shift, ?object $first, ?object $last, array &$statusesForLog
    ): void {
        Log::info('AttendanceProcessingService IncompleteInOut check', [
            'date' => $date,
            'first' => $first->punch_datetime ?? null,
            'last' => $last->punch_datetime ?? null,
            'start_check_in_time' => $shift->start_check_in_time ?? null,
            'first_half_day' => $shift->first_half_day ?? null,
        ]);
        if (!$shift || !$first || $last) {
            return;
        }

        if (
            !$this->manualOutOnly &&
            strtotime($first->punch_datetime) >= strtotime($date . ' ' . $shift->start_check_in_time) &&
            strtotime($first->punch_datetime) <= strtotime($date . ' ' . $shift->first_half_day)
        ) {
            $statusesForLog[] = 11; // Incomplete Out
            Log::info('AttendanceProcessingService marked Incomplete Out (11)', [
                'date' => $date,
                'first' => $first->punch_datetime ?? null,
            ]);
        } else {
            $statusesForLog[] = 10; // Incomplete In
            Log::info('AttendanceProcessingService marked Incomplete In (10)', [
                'date' => $date,
                'first' => $first->punch_datetime ?? null,
            ]);
        }
    }

    private function applyEarlyOutStatus(
        object $row, string $date, ?object $shift, ?object $last, string $shiftEnd, array &$statusesForLog
    ): void {
        if (!$last || !$shift) {
            return;
        }

        if (
            strtotime($last->punch_datetime) >= strtotime($date . ' ' . $shift->clock_out_start_time) &&
            strtotime($last->punch_datetime) <  strtotime($date . ' ' . $shiftEnd)
        ) {
            $statusesForLog[] = 7; // Early Out
            $approvedEarlyOut = $row->hasEarlyOutRequests->where('out_date', $date)->first();

            if($approvedEarlyOut){
                $statusesForLog[] = 23; // Early Out Authorized
            }
        }
    }

    /**
     * Approved half-day leave on a day with punches. The leave covers one half; only the other
     * half is judged, and the day is never turned into full absent (0/15).
     *  - 2nd-half leave (6): 1st half worked = in by end_check_in_time and out at/after first_half_day
     *    → Present (+Late); otherwise 1st half absent (3). No early out on this day.
     *  - 1st-half leave (4): 2nd half worked = in before clock_out_start_time and out at/after it
     *    (or an approved early out from clock_out_start_time − 1 hour) → Present (+Late from second_half_day),
     *    early out as usual; otherwise 2nd half absent (5).
     * A single punch (10/11, already logged) keeps the worked half as Present.
     * Returns false when there is no half-day leave on the date (normal rules apply).
     */
    private function applyHalfDayLeaveStatus(
        object $row, string $date, object $shift, object $first, ?object $last,
        string $shiftStart, string $shiftEnd, int $grace, string $now,
        ?Collection $leaveApplicationDetails, array &$statusesForLog
    ): bool {
        // ponytail: day-shift times only (all compared on $date); night shifts keep the old rules
        // until half-day boundaries that cross midnight are needed
        if ((int) ($shift->is_overnight ?? 0) === 1) {
            return false;
        }

        $onDate          = $leaveApplicationDetails?->where('leave_date', $date);
        $firstHalfLeave  = $onDate?->firstWhere('first_second_half', 4);
        $secondHalfLeave = $onDate?->firstWhere('first_second_half', 6);
        if (!$firstHalfLeave && !$secondHalfLeave) {
            return false;
        }

        $this->leave_application_id = ($firstHalfLeave ?? $secondHalfLeave)->leave_application_id;
        $at  = fn (string $time) => strtotime($date . ' ' . $time);
        $in  = strtotime($first->punch_datetime);
        $out = $last ? strtotime($last->punch_datetime) : null; // null = single punch
        $incompleteIn = in_array(10, $statusesForLog, true);

        if ($firstHalfLeave && $secondHalfLeave) {
            array_push($statusesForLog, 4, 6);
            return true;
        }

        if ($secondHalfLeave) {
            $firstHalfWorked = !$incompleteIn
                && $in <= $at($shift->end_check_in_time)
                && ($out === null || $out >= $at($shift->first_half_day));

            if ($firstHalfWorked) {
                $this->applyPresentOrLateStatus($row, $date, $shift, $first, $last, $shiftStart, $grace, $now, $statusesForLog);
            } else {
                $statusesForLog[] = 3; // Half-day 1st (Unapproved) — left before first_half_day / came after check-in window
            }
            $statusesForLog[] = 6; // Half-day 2nd (Approved)
            return true;
        }

        $statusesForLog[] = 4; // Half-day 1st (Approved)
        $outFrom = $at($shift->clock_out_start_time);
        $authorizedEarlyOut = $out !== null && $out < $outFrom
            && $out >= strtotime($date . ' ' . $shift->clock_out_start_time . ' -1 hour')
            && $row->hasEarlyOutRequests?->where('out_date', $date)->first();
        $secondHalfWorked = $incompleteIn
            || ($in < $outFrom && ($out === null || $out >= $outFrom || $authorizedEarlyOut));

        if (!$secondHalfWorked) {
            $statusesForLog[] = 5; // Half-day 2nd (Unapproved)
            return true;
        }

        $this->isAbsentInFirstHalf = true; // late is judged from second_half_day
        $this->applyPresentOrLateStatus($row, $date, $shift, $first, $last, $shiftStart, $grace, $now, $statusesForLog);
        if ($authorizedEarlyOut) {
            array_push($statusesForLog, 7, 23); // Early Out + Early Out Authorized
        } else {
            $this->applyEarlyOutStatus($row, $date, $shift, $last, $shiftEnd, $statusesForLog);
        }
        return true;
    }

    /** Returns true if a first-half-day flag was set. */
    private function applyFirstHalfDayStatus(
        string $date, ?object $shift, ?object $first, ?object $last,
        ?Collection $leaveApplicationDetails, array &$statusesForLog
    ): bool {

        /* if (
            !$first || !$last || !$shift ||
            !(strtotime($first->punch_datetime) > strtotime($date . ' ' . $shift->end_check_in_time) && strtotime($first->punch_datetime) < strtotime($date . ' ' . $shift->first_half_day)) ||
            !(strtotime($last->punch_datetime) >= strtotime($date . ' ' . $shift->clock_out))
        ) */

            //Log::warning('Debug FirstHalfDayStatus:', ['punch_datetime1'=>$first->punch_datetime, 'punch_datetime2'=>$last->punch_datetime, 'end_check_in_time'=>$shift->end_check_in_time, 'second_half_day'=>$shift->second_half_day]);

        if (
            $first && $last && $shift &&
            (strtotime($first->punch_datetime) > strtotime($date . ' ' . $shift->end_check_in_time) && strtotime($first->punch_datetime) < strtotime($date . ' ' . $shift->clock_out_start_time)) &&
            (strtotime($last->punch_datetime) >= strtotime($date . ' ' . $shift->clock_out))
        ) {
            if ($leaveApplicationDetails && $leaveApplicationDetails->where('first_second_half', 4)->contains('leave_date', $date)) {
                $this->leave_application_id = $leaveApplicationDetails->where('first_second_half', 4)->where('leave_date', $date)->first()->leave_application_id;
                $statusesForLog[] = 4; // Half-day 1st (Approved)
            } else {
                $statusesForLog[] = 3; // Half-day 1st (Unapproved)
            }
            $this->isAbsentInFirstHalf = true;
            return true;
        }else{
            return false;
        }
    }

    private function applySecondHalfDayStatus(
        string $date, ?object $shift, ?object $first, ?object $last,
        ?Collection $leaveApplicationDetails, bool $has_halfday_leave, array &$statusesForLog,
        ?Collection $earlyOutRequests = null
    ): void {
        //Log::info('Before Debug SecondHalfDayStatus:', ['date'=>$date, 'shift'=>$shift, 'first'=>$first, 'last'=>$last, 'has_halfday_leave'=>$has_halfday_leave, 'leaveApplicationDetails'=>$leaveApplicationDetails]);
        if (
            $has_halfday_leave || !$first || !$last || !$shift ||
            (strtotime($first->punch_datetime) > strtotime($date . ' ' . $shift->first_half_day . ' +90 minutes')) ||
            !(strtotime($last->punch_datetime)  < strtotime($date . ' ' . $shift->clock_out_start_time))
        ) {

            return;
        }
        //Log::info('After Debug SecondHalfDayStatus:', ['date'=>$date, 'shift'=>$shift, 'first'=>$first, 'last'=>$last, 'has_halfday_leave'=>$has_halfday_leave, 'leaveApplicationDetails'=>$leaveApplicationDetails]);


        //consider as early out if there is approved earlyout application for (clock_out_start_time - 1 hour)
        // (requests are eager-loaded approved-only: approval_status = 1, not deleted)
        $specialEarlyOutFrom = strtotime($date . ' ' . $shift->clock_out_start_time . ' -1 hour');
        if (
            strtotime($last->punch_datetime) >= $specialEarlyOutFrom &&
            $earlyOutRequests?->where('out_date', $date)->first()
        ) {
            $statusesForLog[] = 7;  // Early Out
            $statusesForLog[] = 23; // Early Out Authorized
            return; // not a 2nd-half absent
        }

        if ($leaveApplicationDetails && $leaveApplicationDetails->where('first_second_half', 6)->contains('leave_date', $date)) {
            $this->leave_application_id = $leaveApplicationDetails->where('first_second_half', 6)->where('leave_date', $date)->first()->leave_application_id;
            $statusesForLog[] = 6; // Half-day 2nd (Approved)
        } else {
            $statusesForLog[] = 5; // Half-day 2nd (Unapproved)
        }
    }

    private function applyBothHalfDayAbsentStatus(
        string $date, ?object $shift, ?object $first, ?object $last,
        array &$statusesForLog
    ): void {
        //Log::warning('Debug BothHalfDayAbsentStatus:', ['date'=>$date, 'shift'=>$shift, 'first'=>$first, 'last'=>$last, 'leave_application_id'=>$this->leave_application_id]);
        if (!$first || !$last || !$shift) {
            return;
        }

        $condition1 = strtotime($first->punch_datetime) >= strtotime($date . ' ' . $shift->end_check_in_time)
            && $last
            && strtotime($last->punch_datetime) <= strtotime($date . ' ' . $shift->clock_out_start_time);

        $condition2 = strtotime($first->punch_datetime) > strtotime($date . ' ' . $shift->first_half_day)
            && $last
            && strtotime($last->punch_datetime) <= strtotime($date . ' ' . $shift->clock_out_start_time);

        $condition3 = strtotime($first->punch_datetime) >= strtotime($date . ' ' . $shift->start_check_in_time)
            && strtotime($first->punch_datetime) <= strtotime($date . ' ' . $shift->end_check_in_time)
            && $last
            && strtotime($last->punch_datetime) <= strtotime($date . ' ' . $shift->first_half_day);

        $condition4 = (strtotime($first->punch_datetime) > strtotime($date . ' ' . $shift->first_half_day) &&  strtotime($first->punch_datetime) < strtotime($date . ' ' . $shift->clock_out_start_time))
            // stayed till clock_out = first-half absent only (applyFirstHalfDayStatus), never full absent
            && $last && strtotime($last->punch_datetime) < strtotime($date . ' ' . $shift->clock_out);

        if ($condition1 || $condition2 || $condition3 || $condition4) {
            $statusesForLog[] = 0;  // Absent
            $statusesForLog[] = 15; // Absent (2 half-days)
            //delete status from $statusesForLog[] if value 2 exist there
            $statusesForLog = array_values(array_diff($statusesForLog, [2,1]));
        }
    }

    // ─── Row builders ────────────────────────────────────────────────────────

    private function normalizeAttendanceTimes(
        string $date,
        ?string $inTime,
        ?string $outDate,
        ?string $outTime,
        array $statusesForLog
    ): array {
        if (in_array(10, $statusesForLog, true)) {
            $outTime = $inTime;
            $outDate = $outDate ?? $date;
            $inTime = null;
        }

        return [$inTime, $outDate, $outTime];
    }

    private function buildAttendanceRow(
        object $row, string $date, ?object $shift,
        ?string $inTime, ?string $outDate, ?string $outTime,
        bool $transferedToOTStatus,
        ?object $publicHoliday, ?object $empHoliday,
        int $isJoin, string $now, float $workingHours = 0
    ): array {
        Log::info('leave id: '.$this->leave_application_id);
        $rosterId = $row->hasRosterAssignment?->first()?->roster_id ?? null;
        return [
            'emp_code'                                   => $row->emp_code,
            'employee_user_id'                           => $row->employee_user_id,
            'branch_id'                                  => $row->branch_id,
            'department_id'                              => $row->department_id,
            'section_id'                                 => $row->section_id,
            'sub_section_id'                             => $row->sub_section_id,
            'shift_id'                                   => $shift->id ?? null,
            'leave_id'                                   => $this->leave_application_id ?? null,
            'shift_start_time'                           => $shift->clock_in      ?? '09:00:00',
            'shift_grace_time'                           => $shift->shift_grace_time ?? 0,
            'shift_end_time'                             => $shift->clock_out     ?? '18:00:00',
            'date'                                       => $date,
            'in_time'                                    => $inTime,
            'out_date'                                   => $outDate,
            'out_time'                                   => $outTime,
            'on_leave_status'                            => null,
            'transfered_to_ot'                           => $transferedToOTStatus ? 1 : 0,
            'is_holiday'                                 => ($publicHoliday || $empHoliday) ? 1 : 0,
            'is_join'                                    => $isJoin,
            'is_manual'                                  => $this->isManual,
            'is_roster'                                  => $rosterId ? 1 : 0,
            'roster_id'                                  => $rosterId,
            'absent_bridge'                              => 0,
            'source'                                     => $this->source,
            'is_corrected'                               => $this->isCorrected,
            'working_hours'                              => $workingHours,
            'employee_applied_attendance_correction_id'  => null,
            'created_user_id'                            => $this->systemUserId,
            'updated_user_id'                            => $this->systemUserId,
            'deleted_user_id'                            => null,
            'created_at'                                 => $now,
            'remarks'                                    => $this->remarks,
        ];   
    }

    private function buildStatusLogRows(
        int $employeeUserId,
        string $date, string $now, array $statuses
    ): array {
        $statuses = $this->applyApprovedSpecialLeave($employeeUserId, $date, $statuses);
        $rows = [];
        foreach ($statuses as $status) {
            $rows[] = [
                'employee_user_id'       => $employeeUserId,
                'employee_attendance_id' => null, // filled by the job after bulk insert
                'leave_application_id'   => $this->leave_application_id ?? null,
                'attendance_status'      => $status,
                'attendance_date'        => $date,
                'created_user_id'        => $this->systemUserId,
                'created_at'             => $now,
            ];
        }
        return $rows;
    }

    /**
     * Special Leave is approved in hr-admin-backend and kept in employee_special_leaves (day_part 8 full, 4 1st half,
     * 6 2nd half). Every job that rebuilds a day comes through here, so an approved SPL is re-applied:
     * - full day on a still absent day (0 / 15, nothing worked or on leave) => 24 SPL
     * - a half: its half absent code goes, 3 => 32 SPL(FH) Special Leave (1st Half), 5 => 33 SPL(SH) Special Leave (2nd Half).
     *   On a day with nothing worked (0 / 15) the day first becomes 3 + 5, so the other half stays half absent.
     * Present, late or leave on the day or half wins over SPL. An approved SPL that can no longer be applied
     * (e.g. an incomplete in/out corrected to present) is removed and its days go back to the SPL balance.
     */
    private function applyApprovedSpecialLeave(int $employeeUserId, string $date, array $statuses): array
    {
        static $tableExists = null; // the table comes with hr-admin-backend's migration; never break attendance before it exists
        static $hasDayPart = null;
        $absentCodes = [0, 15];
        $halfAbsentCode = [4 => 3, 6 => 5];
        $splCode = [4 => 32, 6 => 33];

        $tableExists ??= Schema::hasTable('employee_special_leaves');
        if (!$tableExists) {
            return $statuses;
        }
        $hasDayPart ??= Schema::hasColumn('employee_special_leaves', 'day_part');

        // read even on a present day: that is when an approved SPL has to be taken back
        $spls = DB::table('employee_special_leaves')
            ->where('employee_user_id', $employeeUserId)
            ->where('leave_date', $date)
            ->where('acceptance_status', 1) // approved
            ->whereNull('deleted_at')
            ->get(['id', $hasDayPart ? 'day_part' : DB::raw('8 as day_part')]);
        if ($spls->isEmpty()) {
            return $statuses;
        }
        $parts = $spls->map(fn ($spl) => (int) $spl->day_part)->all();

        $fullAbsent = array_intersect($statuses, $absentCodes) && !array_intersect($statuses, [1, 2, 8]);
        if ($fullAbsent && in_array(8, $parts, true)) {
            $statuses = array_values(array_diff($statuses, $absentCodes));
            $statuses[] = 24; // Special Leave
        } elseif ($halves = array_intersect([4, 6], $parts)) {
            if ($fullAbsent) {
                $statuses = array_merge(array_values(array_diff($statuses, $absentCodes)), [3, 5]);
            }
            foreach ($halves as $part) {
                if (in_array($halfAbsentCode[$part], $statuses)) {
                    $statuses = array_values(array_diff($statuses, [$halfAbsentCode[$part]]));
                    $statuses[] = $splCode[$part];
                }
            }
        }

        $notApplied = $spls->filter(fn ($spl) => !in_array((int) $spl->day_part === 8 ? 24 : $splCode[(int) $spl->day_part], $statuses));
        if ($notApplied->isNotEmpty()) {
            $this->removeSpecialLeave($employeeUserId, $date, $notApplied);
        }
        return $statuses;
    }

    // The day is no longer absent: the SPL rows are soft deleted and their days (full 1, half 0.5) go back to the
    // SPL balance (leave head 3) of the day's fiscal year, the row hr-admin-backend charged on approval.
    // shortcut: runs before the job writes the day; if that write then fails the next rebuild of the day still finds it present.
    private function removeSpecialLeave(int $employeeUserId, string $date, Collection $spls): void
    {
        $now = date('Y-m-d H:i:s');
        DB::transaction(function () use ($employeeUserId, $date, $spls, $now) {
            $days = 0;
            foreach ($spls as $spl) {
                $removed = DB::table('employee_special_leaves')->where('id', $spl->id)->whereNull('deleted_at')->update([
                    'deleted_at'     => $now,
                    'deleted_by'     => $this->systemUserId,
                    'action_remarks' => DB::raw("CONCAT(COALESCE(action_remarks, ''), ' [Removed on recalculation: the day is no longer absent]')"),
                    'updated_at'     => $now,
                ]);
                $days += $removed ? ((int) $spl->day_part === 8 ? 1 : 0.5) : 0;
            }
            if (!$days) {
                return;
            }
            $this->removeSpecialLeaveLeaveDays($employeeUserId, $date, $spls, $now);
            $policyId = DB::table('employee_official_information')->where('employee_user_id', $employeeUserId)->whereNull('deleted_at')->value('leave_policy_id');
            $balanceId = DB::table('employee_leave_balances')
                ->where('employee_user_id', $employeeUserId)
                ->where('leave_head_id', 3)
                ->where('leave_policy_id', $policyId)
                ->where('fiscal_year', (int) substr($date, 0, 4))
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->value('id');
            if ($balanceId) {
                DB::table('employee_leave_balances')->where('id', $balanceId)->update([
                    'used'            => DB::raw("used - $days"),
                    'current_balance' => DB::raw("current_balance + $days"),
                    'updated_at'      => $now,
                ]);
            }
            Log::info('Special leave removed on recalculation', ['employee_user_id' => $employeeUserId, 'date' => $date, 'ids' => $spls->pluck('id')->all(), 'days' => $days]);
        });
        // the old ERP leave SPL-{id} goes too (after commit; a failure is only logged)
        app(OldErpSpecialLeaveService::class)->remove($spls->pluck('id')->all());
    }

    // The SPL leave hr-admin-backend made on approval (head 3, remarks "[Special Leave SPL-...]") loses the same days;
    // a leave with no day left is soft deleted. Its balance is not touched here: removeSpecialLeave gives it back once.
    private function removeSpecialLeaveLeaveDays(int $employeeUserId, string $date, Collection $spls, string $now): void
    {
        $details = DB::table('leave_application_details as d')
            ->join('leave_applications as l', 'l.id', '=', 'd.leave_application_id')
            ->where('d.employee_user_id', $employeeUserId)
            ->where('d.leave_date', $date)
            ->where('d.leave_head_id', 3)
            ->whereIn('d.first_second_half', $spls->pluck('day_part')->map(fn ($part) => (int) $part)->all())
            ->where('l.remarks', 'like', '[Special Leave %')
            ->whereNull('d.deleted_at')->whereNull('l.deleted_at')
            ->get(['d.id', 'd.leave_application_id', 'd.first_second_half']);

        foreach ($details as $detail) {
            DB::table('leave_application_details')->where('id', $detail->id)->update(['deleted_at' => $now, 'deleted_by' => $this->systemUserId]);
            $leaveDays = (int) $detail->first_second_half === 8 ? 1 : 0.5;
            DB::table('leave_applications')->where('id', $detail->leave_application_id)->update([
                'applied_days' => DB::raw("applied_days - $leaveDays"),
                'updated_at'   => $now,
            ]);
            $left = DB::table('leave_application_details')->where('leave_application_id', $detail->leave_application_id)->whereNull('deleted_at')->exists();
            if (!$left) {
                DB::table('leave_applications')->where('id', $detail->leave_application_id)->update([
                    'deleted_at' => $now,
                    'deleted_by' => $this->systemUserId,
                    'remarks'    => DB::raw("CONCAT(remarks, ' [Removed on recalculation: the day is no longer absent]')"),
                ]);
            }
        }
    }

    private function makeRowKey(
        string $empCode, int $employeeUserId, string $date,
        ?string $inTime, ?string $outTime, string $now
    ): string {
        return $empCode . '|' . $employeeUserId . '|' . $date . '|' . ($inTime ?? '') . '|' . ($outTime ?? '') . '|' . $now;
    }
}
