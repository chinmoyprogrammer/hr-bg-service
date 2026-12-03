<?php

namespace App\Jobs;

use App\Support\RunTracker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Compensatory leave (CPL, head 5) expiry. task-scheduler fires it at 00:00, so a day whose
 * validity_date was yesterday goes now. Each open earned day past its validity_date is marked
 * Vanished (leave_final_destination 3) and taken off its balance row's current_balance, so it can
 * no longer be taken as leave. It stays encashable: hr-admin-backend CompensatoryLeaveLedger
 * settles a vanished day without cutting current_balance again.
 * Catches up on its own: every open day with validity_date < date, not just yesterday's.
 * Skipped: days a pending CPL leave dated inside their validity will take on approval (neededByPendingLeave).
 */
class CplExpiryJob extends Job implements ShouldQueue
{
    private const HEAD = 5;
    private const OPEN = 0;
    private const VANISHED = 3;

    protected array $payload;

    public function __construct(array $payload = [])
    {
        $this->payload = $payload;
        $this->connection = 'rabbitmq';
        $this->queue = 'cplExpiry_queue';
    }

    public function handle(): void
    {
        $date = $this->payload['date'] ?? date('Y-m-d');
        $userId = (int) env('SYSTEM_USER_ID', 566);

        $expired = DB::transaction(function () use ($date, $userId) {
            $rows = DB::table('employee_leave_achieve_log')
                ->where('leave_head_id', self::HEAD)
                ->where('leave_final_destination', self::OPEN)
                ->where('validity_date', '<', $date)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->get(['id', 'employee_user_id', 'employee_leave_balance_id', 'leave_count']);
            $kept = $this->neededByPendingLeave($rows->pluck('employee_user_id')->unique()->all());
            $rows = $rows->reject(fn ($r) => isset($kept[$r->id]));

            $now = date('Y-m-d H:i:s');
            foreach ($rows->groupBy('employee_leave_balance_id') as $balanceId => $group) {
                DB::table('employee_leave_balances')->where('id', $balanceId)->whereNull('deleted_at')->update([
                    'current_balance' => DB::raw('current_balance - ' . (float) $group->sum('leave_count')),
                    'updated_user_id' => $userId,
                    'updated_at'      => $now,
                ]);
            }
            // destination in the where: a re-run never takes the same day twice
            DB::table('employee_leave_achieve_log')->whereIn('id', $rows->pluck('id'))->where('leave_final_destination', self::OPEN)->update([
                'leave_final_destination' => self::VANISHED,
                'updated_user_id'         => $userId,
                'updated_at'              => $now,
            ]);

            return $rows->count();
        });

        Log::info('CplExpiryJob: expired CPL days taken off the leave balance', ['date' => $date, 'days' => $expired]);
        RunTracker::metric('expired', $expired);
    }

    /**
     * Days that CPL leave applications still waiting for approval will take, as [achieve log id => true].
     * Same pick as hr-admin-backend CompensatoryLeaveLedger::availForLeave() on approval: per leave date
     * (oldest first) the open, not held day valid on that date that expires soonest. Such a day stays open,
     * so the leave still passes the balance check when it is approved after the day expired. If the leave is
     * rejected, the next run vanishes the day.
     */
    private function neededByPendingLeave(array $employeeUserIds): array
    {
        if (!$employeeUserIds) {
            return [];
        }
        $leaveDates = DB::table('leave_application_details as d')
            ->join('leave_applications as a', 'a.id', '=', 'd.leave_application_id')
            ->where('a.leave_head_id', self::HEAD)
            ->where('a.approval_status', 3) // pending
            ->whereNull('a.deleted_at')
            ->whereNull('a.deleted_by')
            ->whereNull('d.deleted_at')
            ->where(fn ($q) => $q->whereNull('d.is_bridged')->orWhere('d.is_bridged', 0))
            ->whereIn('a.employee_user_id', $employeeUserIds)
            ->orderBy('d.leave_date')
            ->get(['a.employee_user_id', 'd.leave_date'])
            ->groupBy('employee_user_id');
        if ($leaveDates->isEmpty()) {
            return [];
        }

        $openDays = DB::table('employee_leave_achieve_log')
            ->where('leave_head_id', self::HEAD)
            ->where('leave_final_destination', self::OPEN)
            ->whereNull('employee_encashment_log_id')
            ->whereNull('deleted_at')
            ->whereIn('employee_user_id', $leaveDates->keys()->all())
            ->orderBy('validity_date')->orderBy('earned_date')->orderBy('id')
            ->get(['id', 'employee_user_id', 'validity_date'])
            ->groupBy('employee_user_id');

        $kept = [];
        foreach ($leaveDates as $employeeUserId => $dates) {
            $days = $openDays->get($employeeUserId, collect());
            foreach ($dates as $leave) {
                $day = $days->first(fn ($d) => !isset($kept[$d->id]) && $d->validity_date >= $leave->leave_date);
                if ($day) {
                    $kept[$day->id] = true;
                }
            }
        }
        return $kept;
    }
}
