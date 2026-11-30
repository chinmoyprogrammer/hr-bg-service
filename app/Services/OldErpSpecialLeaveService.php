<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * hr-admin-backend sends each approved Special Leave day to the old ERP as leave SPL-{employee_special_leaves.id}
 * (old_erp_synced = 1). When recalculation takes a day back (it is no longer absent), the old ERP leave goes too:
 * deny + delete there. Not blocking: a failure is logged and the row keeps old_erp_synced = 1, so it can be found.
 */
class OldErpSpecialLeaveService
{
    public function remove(array $splIds): void
    {
        if (!$splIds || !old_erp_sync_enabled('apiLeaves') || empty(env('OLD_ERP_API_KEY'))) {
            return;
        }
        $hasColumn = \Illuminate\Support\Facades\Schema::hasColumn('employee_special_leaves', 'old_erp_synced');
        if (!$hasColumn) {
            return;
        }

        $synced = DB::table('employee_special_leaves')->whereIn('id', $splIds)->where('old_erp_synced', 1)->pluck('id');
        $actor = (int) env('SYSTEM_USER_ID', 566);
        foreach ($synced as $id) {
            $externalId = 'SPL-' . $id;
            if ($this->post("deny", $externalId, $actor) && $this->post("delete", $externalId, $actor)) {
                DB::table('employee_special_leaves')->where('id', $id)->update(['old_erp_synced' => 0]);
            }
        }
    }

    private function post(string $action, string $externalId, int $actor): bool
    {
        $url = rtrim(env('OLD_ERP_API_URL', 'http://30.30.28.73:8080/erp/erp/api'), '/') . "/apiLeaves/{$action}?external_id={$externalId}";
        try {
            $response = Http::timeout(10)->withHeaders(['X-API-KEY' => env('OLD_ERP_API_KEY')])->asJson()
                ->post($url, ['action_by_emp_id' => $actor]);
        } catch (\Throwable $e) {
            Log::error("Old ERP SPL {$action} error", ['external_id' => $externalId, 'error' => $e->getMessage()]);
            return false;
        }
        if ($response->successful()) {
            Log::info("Old ERP SPL {$action} done", ['external_id' => $externalId]);
            return true;
        }
        Log::error("Old ERP SPL {$action} failed", ['external_id' => $externalId, 'status' => $response->status(), 'response' => $response->json() ?? $response->body()]);
        return false;
    }
}
