<?php

namespace App\Jobs;

use App\Support\RunTracker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Daily: does every active employee have this year's leave, weekends and public holidays?
 * The 1 January jobs (FiscalYearClosingJob, InsertWeekendHolidaysJob) can't tell when they left someone out.
 * - No leave row at all: given here by FiscalYearClosingJob's own rules (also when that job never ran).
 * - The rest needs a person: HR Admins get a notification, and the logged errors mark the run on the Jobs page.
 */
class YearSetupCheckJob extends Job implements ShouldQueue
{
    // Leave is checked from this year on. Staff without 2026 rows stay as they are: giving them 2026 days
    // now would be forwarded or encashed at the year end.
    private const FIRST_LEAVE_YEAR = 2027;
    private const REGULAR = 69;
    private const WEEKEND = 8; // holiday_types.id, every year
    private const NOT_YEARLY_LEAVE = [3, 5, 6]; // special, compensatory, unpaid

    protected array $payload;

    public function __construct(array $payload = [])
    {
        $this->payload = $payload;
        $this->connection = 'rabbitmq';
        $this->queue = 'yearSetupCheck_queue';
    }

    public function handle(): void
    {
        $date = $this->payload['date'] ?? date('Y-m-d');
        $year = (int) substr($date, 0, 4);
        $employees = DB::table('employee_official_information as e')
            ->join('users as u', 'u.id', '=', 'e.employee_user_id')
            ->where('u.status', 1)->whereNull('u.deleted_at')->whereNull('e.deleted_at')
            ->orderBy('e.emp_code')
            ->get(['e.employee_user_id as id', 'e.emp_code', 'e.employee_type_id', 'e.joining_date', 'e.provisioner_days', 'e.leave_policy_id'])
            ->keyBy('id');

        $given = 0;
        $problems = [];
        if ($year >= self::FIRST_LEAVE_YEAR) {
            $given = $this->giveMissingLeave($employees, $year);
            $problems["No $year leave balance"] = $this->withoutLeave($employees, $year, $date);
        }
        $rules = DB::table('employee_weekend_days')->whereNull('deleted_at')->whereNull('deleted_by')->pluck('employee_user_id')->flip();
        $weekends = DB::table('holidays')->where('year', $year)->where('holiday_type_id', self::WEEKEND)->whereNull('deleted_at')
            ->distinct()->pluck('employee_user_id')->flip();
        // no row in employee_weekend_days = needs no weekend, so only staff with one are checked
        $problems["$year weekends not created"] = $employees->filter(fn ($e) => isset($rules[$e->id]) && !isset($weekends[$e->id])
            && $e->joining_date < "$year-12-15"); // a later joiner may have none left
        $dates = $this->holidayDates($year);
        $problems["$year public holidays missing"] = $dates ? $this->withoutHolidays($employees, $year, $dates) : collect();

        $lines = $dates ? [] : ["The $year holiday list is empty"];
        foreach (array_filter($problems, fn ($p) => $p->isNotEmpty()) as $what => $who) {
            Log::error("YearSetupCheckJob: $what", ['emp_codes' => $who->pluck('emp_code')->all()]);
            $lines[] = "$what: {$who->count()} employee(s) - " . $who->take(15)->implode('emp_code', ', ') . ($who->count() > 15 ? ' ...' : '');
        }
        if (!$dates) {
            Log::error("YearSetupCheckJob: the $year holiday list is empty");
        }
        RunTracker::metric('leave_given', $given);
        RunTracker::metric('problems', count($lines));
        if ($lines) {
            pushNotificationToRabbitMQ($this->hrAdmins(), 'Employee setup needs attention. ' . implode('. ', $lines), 'notification1');
        }
    }

    // deleted rows count as having had leave: somebody took them away on purpose
    private function giveMissingLeave($employees, int $year): int
    {
        $have = DB::table('employee_leave_balances')->where('fiscal_year', $year)->distinct()->pluck('employee_user_id')->flip();
        $missing = $employees->filter(fn ($e) => !isset($have[$e->id])
            && (!$this->regular($e) || $this->leaveStart($e) <= "$year-01-01")); // later start: prorated days, HR assigns them
        if ($missing->isEmpty()) {
            return 0;
        }
        (new FiscalYearClosingJob(['date' => "$year-01-01", 'employee_user_ids' => $missing->keys()->all()]))->handle();
        $given = DB::table('employee_leave_balances')->where('fiscal_year', $year)->whereIn('employee_user_id', $missing->keys())
            ->distinct()->count('employee_user_id');
        Log::warning("YearSetupCheckJob: gave missing $year leave", ['employees' => $given, 'emp_codes' => $missing->pluck('emp_code')->all()]);
        return $given;
    }

    // no row at all, or Regular with the leave start passed and no yearly leave (casual, sick, ...)
    private function withoutLeave($employees, int $year, string $date)
    {
        $heads = DB::table('employee_leave_balances')->where('fiscal_year', $year)->whereNull('deleted_at')
            ->get(['employee_user_id', 'leave_head_id'])->groupBy('employee_user_id');
        return $employees->filter(function ($e) use ($heads, $date) {
            $mine = $heads->get($e->id, collect())->pluck('leave_head_id');
            return $mine->isEmpty() || ($this->regular($e) && $this->leaveStart($e) <= $date && $mine->diff(self::NOT_YEARLY_LEAVE)->isEmpty());
        });
    }

    // SSD policies: every type gets leave as a regular, from the joining date
    private function regular(object $e): bool
    {
        return $e->employee_type_id == self::REGULAR || leavePolicyIgnoresType($e->leave_policy_id);
    }

    private function leaveStart(object $e): string
    {
        $probation = leavePolicyIgnoresType($e->leave_policy_id) ? 0 : (int) $e->provisioner_days;
        return $e->joining_date ? date('Y-m-d', strtotime("$e->joining_date +$probation days")) : '';
    }

    // dates of the year's holiday lists, as InsertWeekendHolidaysJob reads them
    private function holidayDates(int $year): array
    {
        return DB::table('holiday_types')->where('for_year', $year)->where('id', '!=', self::WEEKEND)->whereNull('deleted_at')->pluck('day_month_collection')
            ->flatMap(fn ($json) => array_column(json_decode((string) $json, true) ?: [], 'date'))->unique()->values()->all();
    }

    // deleted rows count as present: that holiday was taken off this employee on purpose
    private function withoutHolidays($employees, int $year, array $dates)
    {
        $have = [];
        foreach (DB::table('holidays')->where('year', $year)->where('holiday_type_id', '!=', self::WEEKEND)->get(['employee_user_id', 'date']) as $h) {
            $have[$h->employee_user_id][substr($h->date, 0, 10)] = true;
        }
        return $employees->filter(fn ($e) => collect($dates)->contains(fn ($d) => $d >= (string) $e->joining_date && !isset($have[$e->id][$d])));
    }

    private function hrAdmins(): array
    {
        return DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->join('users as u', 'u.id', '=', 'ur.user_id')
            ->where('r.code', 'hr_admin')->where(fn ($q) => $q->whereNull('ur.valid_to')->orWhere('ur.valid_to', '>=', date('Y-m-d')))
            ->where('u.status', 1)->whereNull('u.deleted_at')->distinct()->pluck('u.id')->all();
    }
}
