<?php

namespace App\Jobs;

use App\Services\MealSettingChanges;
use App\Support\RunTracker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Moves employees of CONFIRMED (HR 2nd approval) Periodic transfers once effective_date arrives
 * (task-scheduler fires it at 00:00). Mirrors hr-admin-backend
 * EmployeeTransferRequestController::applyTransfer().
 * Meal settings planned for the date start in the same run (MealSettingChanges).
 */
class EmployeeTransferApplyJob extends Job implements ShouldQueue
{
    // hr-admin-backend EmployeeTransferRequest constants
    private const TYPE_PERIODIC = 2;
    private const STATUS_CONFIRMED = 7;
    private const STATUS_COMPLETED = 4;

    protected array $payload;

    public function __construct(array $payload = [])
    {
        $this->payload = $payload;
        $this->connection = 'rabbitmq';
        $this->queue = 'employeeTransferApply_queue';
    }

    public function handle(): void
    {
        $date = $this->payload['date'] ?? date('Y-m-d');
        Log::warning('EmployeeTransferApplyJob:', ['date'=>$date]);

        $transfers = DB::table('employee_transfer_requests')
            ->where('transfer_type', self::TYPE_PERIODIC)
            ->where('status', self::STATUS_CONFIRMED)
            ->whereDate('effective_date', '<=', $date)
            ->whereNull('deleted_at')
            ->get();

        $done = 0;
        foreach ($transfers as $transfer) {
            try {
                $applied = DB::transaction(function () use ($transfer) {
                    $now = date('Y-m-d H:i:s');

                    // status in the where: a re-run never applies the same transfer twice
                    $claimed = DB::table('employee_transfer_requests')
                        ->where('id', $transfer->id)
                        ->where('status', self::STATUS_CONFIRMED)
                        ->update(['status' => self::STATUS_COMPLETED, 'completed_at' => $now, 'updated_at' => $now]);
                    if (!$claimed) {
                        return false;
                    }

                    $updated = DB::table('employee_official_information')
                        ->where('employee_user_id', $transfer->employee_user_id)
                        ->whereNull('deleted_at')
                        ->update([
                            'branch_id'                    => $transfer->to_branch_id,
                            'department_id'                => $transfer->to_department_id,
                            'section_id'                   => $transfer->to_section_id,
                            'sub_section_id'               => $transfer->to_sub_section_id,
                            'reporting_supervisor_user_id' => $transfer->to_reporting_supervisor_user_id,
                            'updated_user_id'              => $transfer->updated_user_id,
                            'updated_at'                   => $now,
                        ]);
                    if (!$updated) {
                        throw new \RuntimeException('Official information not found for employee ' . $transfer->employee_user_id);
                    }

                    // org history (table owned by hr-admin-backend): the employee sits here from the effective date
                    DB::table('employee_org_histories')->insert([
                        'employee_user_id' => $transfer->employee_user_id,
                        'branch_id'        => $transfer->to_branch_id ?: null,
                        'department_id'    => $transfer->to_department_id ?: null,
                        'section_id'       => $transfer->to_section_id ?: null,
                        'sub_section_id'   => $transfer->to_sub_section_id ?: null,
                        'effective_from'   => date('Y-m-d', strtotime($transfer->effective_date)),
                        'source'           => 'transfer',
                        'source_id'        => $transfer->id,
                        'created_user_id'  => $transfer->updated_user_id,
                        'created_at'       => $now,
                    ]);

                    return true;
                });
            } catch (\Throwable $e) {
                Log::error('EmployeeTransferApplyJob: transfer failed', ['id' => $transfer->id, 'error' => $e->getMessage()]);
                continue;
            }

            if ($applied) {
                $done++;
                pushNotificationToRabbitMQ(
                    $transfer->employee_user_id,
                    'Transfer request ' . $transfer->transfer_number . ': Employee transferred.',
                    'notification1'
                );
            }
        }

        Log::info("EmployeeTransferApplyJob: {$done} of {$transfers->count()} transfers applied for {$date}");
        // No expect_metric for this one: most days nothing is due, so 0 is normal
        RunTracker::metric('applied', $done);
        RunTracker::metric('due', $transfers->count());

        try {
            $meals = MealSettingChanges::apply($date);
        } catch (\Throwable $e) { // its table may be missing: the transfers above are done either way
            $meals = 0;
            Log::error('EmployeeTransferApplyJob: meal settings not applied', ['error' => $e->getMessage()]);
        }
        RunTracker::metric('meal_settings', $meals);

        if ($done || $meals) {
            regenerateEmployeeCache();
        }
    }
}
