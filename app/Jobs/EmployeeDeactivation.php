<?php

namespace App\Jobs;

use App\Models\EmployeeOfficialInformation;
use App\Models\SeparationApplication;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;

class EmployeeDeactivation extends Job implements ShouldQueue
{
    use OldErpApi;

    private const RESOURCE    = 'apiResign';
    private const LOG_CHANNEL = 'old_erp_resign_sync';
    private $subject = '';

    protected array $payload;
    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct(array $payload)
    {
        $this->payload    = $payload;
        $this->connection = 'rabbitmq';
        $this->queue      = 'employeeDeactivation_queue';
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        try {
            // Get today's date
            // missing date would make `effective_date <= null` match nothing
            $deactivateDate = $this->payload['date'] ?? Carbon::today()->toDateString();

            // old ERP first: a ZKBio failure below must not hold it
            $this->approveInOldErp($deactivateDate);

            // 1. Retrieve approved SeparationApplication matching effective_date
            $applications = SeparationApplication::where('status', 'Approved')
                ->where('effective_date', '<=', $deactivateDate)
                ->where('employee_status_updated', 0)
                ->get();

            if ($applications->isEmpty()) {
                Log::info('EmployeeDeactivation: No approved separation applications found for today.');
                return;
            }

            // 2. Deactivate in ERP first: a ZKBio failure below must not keep separated employees active.
            // employee_status_updated stays 0 until ZKBio is done, so the device part retries next run.
            $applications = $applications->filter(function ($application) {
                $user = User::find($application->employee_user_id);
                $resignDate = $application->effective_date->format('Y-m-d');
                if (!$user) {
                    Log::warning("EmployeeDeactivation: User not found for employee_id: {$application->employee_user_id}");
                    return false;
                }
                // already deactivated for this separation, only the device was left, and active again: rejoined
                if ((int) $user->status === 1 && $user->resign_date && Carbon::parse($user->resign_date)->toDateString() === $resignDate) {
                    Log::warning("EmployeeDeactivation: employee_id {$user->id} is active again, device retry dropped.");
                    SeparationApplication::where('id', $application->id)->update(['employee_status_updated' => 1]);
                    return false;
                }
                User::where('id', $user->id)->update(['status' => 0, 'login_eligibility' => 0, 'resign_date' => $resignDate]);
                Log::info("EmployeeDeactivation: User status updated to 0 for employee_id: {$user->id}");
                return true;
            });
            regenerateEmployeeCache();

            // 3. Deactivate in ZKBio, one login for all
            $token = $applications->isEmpty() ? null : getDeviceToken();
            if (!$token) {
                return;
            }
            foreach ($applications as $application) {
                $done = deactivateEmployeeFromDevice(
                    User::find($application->employee_user_id)?->username,
                    EmployeeOfficialInformation::where('employee_user_id', $application->employee_user_id)->value('emp_code_old'),
                    $application->effective_date->format('Y-m-d'),
                    (int) ($application->separation_type_id ?? 1),
                    (string) $application->reason,
                    $token
                );
                if ($done) {
                    SeparationApplication::where('id', $application->id)->update(['employee_status_updated' => 1]);
                }
            }

        } catch (\Exception $e) {
            Log::error('EmployeeDeactivation: Exception occurred.', ['error' => $e->getMessage()]);
        }
    }
    
    /**
     * Approve in the old ERP (/apiResign/approve) the resignations hr-admin created there as pending at final
     * approval (old_erp_resign_synced = 0), once the effective date is reached. Actor = the final HR approver
     * (updated_user_id at approval). A failure is logged and retried on the next run.
     */
    private function approveInOldErp(?string $date): void
    {
        if (!$date || $this->syncDisabled()) {
            return;
        }
        $rows = SeparationApplication::where('status', 'Approved')
            ->where('old_erp_resign_synced', 0)
            ->whereNotNull('old_erp_resign_id')
            ->where('effective_date', '<=', $date)
            ->get();

        foreach ($rows as $row) {
            $this->subject = "separation {$row->id}";
            try {
                $ok = $this->post('approve', ['id' => $row->old_erp_resign_id], ['action_by_emp_id' => (int) ($row->updated_user_id ?? $row->created_user_id)]) !== null
                    || ($this->get(['id' => $row->old_erp_resign_id])['status'] ?? null) === 'approved'; // already approved there
                if ($ok) {
                    SeparationApplication::where('id', $row->id)->update(['old_erp_resign_synced' => 1]);
                }
            } catch (\Throwable $e) {
                $this->log('error', 'approve failed, retry next run', ['error' => $e->getMessage()]);
            }
        }
    }

    private function logSubject(): string
    {
        return $this->subject;
    }
}
