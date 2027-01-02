<?php

use App\Helpers\ApiResponse;
use App\Models\EmployeeOtData;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;




// get device token
if (!function_exists('getDeviceToken'))
{
    function getDeviceToken()
    {
            // Authenticate with ZKBio to get JWT token
            $device_user_name = env('DEVICE_USER_NAME');
            $device_password = env('DEVICE_PASSWORD');
            $jwt_api_url = env('JWT_API_URL');
            

            $tokenResponse = Http::timeout(30)
                ->withOptions(['verify' => false])
                ->post($jwt_api_url, [
                    'username' => $device_user_name,
                    'password' => $device_password
                ]);

            if (!$tokenResponse->successful()) {
                Log::error('EmployeeDeactivation: Failed to get JWT token from ZKBio.', ['response' => $tokenResponse->body()]);
                return;
            }

            $token = (string) $tokenResponse->json('token');
            if ($token === '') {
                Log::error('EmployeeDeactivation: JWT token missing from ZKBio response.', ['response' => $tokenResponse->body()]);
                return;
            }
            return $token;
    }
}

// deactivate employee from device through API
if (!function_exists('deactivateEmployeeFromDevice'))
{
    /**
     * Resign an employee on ZKBio. The resign API wants ZKBio's own employee id, never our emp_code
     * (an old emp_code is often another person's ZKBio id), so the id is looked up by exact code first.
     *
     * true  = nothing left to do: resigned now, already resigned there, or not on the device.
     * false = failed (logged), try again later. Never throws.
     * The same function is in hr-admin-backend, hr-bg-service and mbw-hr-attendance-processing-bg-service.
     */
    function deactivateEmployeeFromDevice($empCode, $empCodeOld = null, ?string $resignDate = null, int $resignType = 1, string $reason = '', ?string $token = null): bool
    {
        $old = (int) $empCodeOld;
        // the device knows people by the old code (short ones stored as 0105), so it goes first:
        // a new code can be another person's old code (2607020 is the old code of 2608006)
        $codes = array_values(array_unique(array_filter([
            $old ? (string) $old : '',
            $old ? str_pad((string) $old, 4, '0', STR_PAD_LEFT) : '',
            trim((string) $empCode),
        ])));
        $context = ['emp_codes' => $codes];

        try {
            $resignUrl = trim((string) env('RESIGN_API_URL', ''));
            $employeesUrl = trim((string) env('DEVICE_EMPLOYEE_API_URL', '')) ?: preg_replace('#/resigns/?$#', '/employees/', $resignUrl);
            if (!$codes || $resignUrl === '' || $employeesUrl === $resignUrl) {
                Log::error('EmployeeDeactivation: no employee code, or RESIGN_API_URL / DEVICE_EMPLOYEE_API_URL not usable.', $context);
                return false;
            }
            $token = $token ?: getDeviceToken();
            if (!$token) {
                return false; // logged in getDeviceToken()
            }

            // a refusal (4xx) is final, only a dead connection or a 5xx is tried again
            $http = fn () => Http::timeout(30)
                ->retry(3, 2000, fn ($e) => !($e instanceof \Illuminate\Http\Client\RequestException) || $e->response->serverError(), false)
                ->withHeaders(['Authorization' => 'JWT ' . $token])
                ->withOptions(['verify' => false]);
            $find = function (string $url, string $code, string $codePath) use ($http) {
                $rows = $http()->get($url, ['emp_code' => $code])->throw()->json('data');
                if (!is_array($rows)) {
                    throw new \RuntimeException("unexpected answer from {$url}");
                }
                // exact match only: never trust the server-side filter with somebody's resignation
                return collect($rows)->first(fn ($row) => (string) data_get($row, $codePath) === $code);
            };

            $deviceId = null;
            foreach ($codes as $code) {
                if ($deviceId = (int) data_get($find($employeesUrl, $code, 'emp_code'), 'id')) {
                    break;
                }
                // ZKBio leaves resigned employees out of /employees/; stop here, the next code may be another person
                if ($find($resignUrl, $code, 'employee.emp_code')) {
                    Log::info('EmployeeDeactivation: already resigned in ZKBio.', $context);
                    return true;
                }
            }
            if (!$deviceId) {
                Log::warning('EmployeeDeactivation: employee is not in ZKBio, nothing to deactivate.', $context);
                return true;
            }

            $response = $http()->post($resignUrl, [
                'employee' => $deviceId,
                'disableatt' => true,
                'resign_type' => $resignType,
                'resign_date' => $resignDate ?? date('Y-m-d'),
                'reason' => $reason,
            ]);
            $context += ['device_employee_id' => $deviceId, 'http' => $response->status(), 'response' => $response->body()];
            if ($response->successful()) {
                Log::info('EmployeeDeactivation: Successfully deactivated employee in ZKBio.', $context);
                return true;
            }
            Log::error('EmployeeDeactivation: Failed to deactivate employee in ZKBio.', $context);
        } catch (\Throwable $e) {
            Log::error('EmployeeDeactivation: ZKBio call failed.', $context + ['error' => $e->getMessage()]);
        }
        return false;
    }
}

if (!function_exists('api_success')) {
    function api_success($data = null, $message = 'Success', $code = 200, $meta = [],$requestId = null) {
        return ApiResponse::success($data, $message, $code, $meta,$requestId );
    }
}

if (!function_exists('api_error')) {
    function api_error($message = 'Error', $code = 500, $errors = [], $meta = [],$requestId = null) {
        return ApiResponse::error($message, $code, $errors, $meta,$requestId );
    }
}

if (!function_exists('formatBDNumber')) 
{
    function formatBDNumber($n) {
        $dec = strpos($n, '.') !== false ? rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.') : $n;
        return preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', preg_replace('/\d(?=(\d{3})+\.)/', '$0,', $dec));

    }
    
}

if (!function_exists('safeCollection')) 
{
    function safeCollection($model, string $relation)
    {
        return $model->relationLoaded($relation) ? ($model->{$relation} ?? collect()) : collect();
    }
}


if (!function_exists('collectionHasNested')) 
{
    function collectionHasNested($collection, callable $checker): bool
    {
        return $collection->isNotEmpty() && $collection->some($checker);
    }
}

if (!function_exists('sendSms'))
{
    function sendSMS($countryCode, $receipentNos, $smsBody)
    {


            if ($countryCode === '+880')
            {
                $countryCode = str_replace('+', '', $countryCode);
                $last10 = substr($receipentNos, -10);
            } else {
                $last10 = $receipentNos;
            }

            $phoneNumber = $countryCode . $last10;



            $data = array('token' => 'multibrand', 'receipentNo' => $phoneNumber, 'smsContent' => $smsBody, 'hostname' => env('SMS_HOSTNAME','mbw-chinmoy-pc'));

            $URL='182.163.102.203:8086/sms_api/send_sms.php';

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL,$URL);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30); //timeout after 30 seconds
            curl_setopt($ch, CURLOPT_RETURNTRANSFER,1);
            $result=curl_exec ($ch);
            // Job monitor: raw curl doesn't fire the Http client events, so record the call here
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            \App\Support\RunTracker::$current?->httpCall([
                'method' => 'POST', 'url' => $URL, 'status' => $result === false || $status === 0 ? null : $status,
                'error' => curl_error($ch), 'request_body' => $data, 'response_body' => is_string($result) ? $result : '',
                'duration_ms' => (int) round(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000),
            ]);
            curl_close($ch);
            return $result;
    }
}

if (!function_exists('getUserId'))
{
    function getUserId()
    {
        $defaultId = (int) env('SYSTEM_USER_ID', 1949);
        try {
            if (app()->bound('x_user_id')) {
                $id = app('x_user_id');
                return is_numeric($id) ? (int) $id : $id;
            }
        } catch (\Throwable $e) {
            return $defaultId;
        }
        try {
            $req = app('request');
            $h = $req ? $req->header('X-User-Id') : null;
            if ($h !== null && $h !== '') {
                return is_numeric($h) ? (int) $h : $h;
            }
        } catch (\Throwable $e) {
            return $defaultId;
        }
        try {
            if (function_exists('auth') && auth() && auth()->id()) {
                return (int) auth()->id();
            }
        } catch (\Throwable $e) {
            return $defaultId;
        }
        return $defaultId;
    }
}

if (!function_exists('pushNotificationToRabbitMQ'))
{
    function pushNotificationToRabbitMQ($userIds, string $message, ?string $queue = null, ?string $url = null )
    {
        $ids = [];
        if (is_array($userIds)) {
            $ids = $userIds;
        } elseif (is_string($userIds)) {
            $ids = array_filter(array_map('trim', explode(',', $userIds)));
        } else {
            $ids = [$userIds];
        }

        $ids = array_values(array_unique(array_map(function($v){
            if (is_numeric($v)) { return (int) $v; } // int: notification-backend finds only int ids, else it sends to everyone
            return trim((string) $v);
        }, $ids)));

        $payload = [
            'type' => 'notification',
            'message' => $message,
            'user_ids' => $ids,
        ];
        if ($url !== null && $url !== '') { $payload['url'] = $url; }

        $queueName = $queue ?: env('NOTIFICATION_RABBITMQ_QUEUE', 'notification1');
        try {
            // $json = json_encode($payload);
            // $connection = app('queue')->connection('rabbitmq');
            // $connection->to($queueName)->pushRaw($json);
                    \Illuminate\Support\Facades\Queue::connection('rabbitmq')->push(
            new \App\Jobs\RabbitMQJob($payload, $queueName),
            '',
            $queueName
        );
            return true;
        } catch (\Throwable $e) {
            app('log')->error('pushNotificationToRabbitMQ failed', ['error' => $e->getMessage(), 'queue' => $queueName, 'payload' => $payload]);
            return false;
        }
    }
}
if (!function_exists('createNotification'))
{
    function createNotification($message,$userId, $type=null, $pushNotification = true)
    {
        if (is_null($userId) && is_int($type)) {
            $users = \App\Models\User::where('user_type_id', $type)
            ->when($type != null, function($query) use ($type) {
                $query->where('user_type_id', $type);
            })
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->get();
        } elseif (is_array($userId)) {
            $users = \App\Models\User::whereIn('id', $userId)->where('status', 1)->whereNull('deleted_at')->get();
        } else {
            $users = \App\Models\User::where('status', 1)->where('id', $userId)->whereNull('deleted_at')->get();
        }

        $notifications = [];
        $userIds = [];

        $now = date('Y-m-d H:i:s');
        foreach ($users as $user) {
            $notifications[] = [
                'user_id'           => $user->id,
                'notification_text' => $message,
                'status'            => 'unread',
                'created_at'        => $now,
                'created_user_id'   => getUserId(),
            ];
            $userIds[] = $user->id;
        }

        \App\Models\Notification::insert($notifications);

        if ($pushNotification == true) {
            pushNotificationToRabbitMQ($userIds, $message, 'notification1');
        }

        // $notification = new \App\Models\Notification();
        // $notification->user_id = $userId;
        // $notification->notification_text = $message;
        // $notification->read_datetime = null;
        // $notification->status = 'unread';
        // $notification->created_at = date('Y-m-d H:i:s');
        // $notification->created_user_id = auth()->id();
        // $notification->save();

    }
}


if(!function_exists('regenerateEmployeeCache'))
{
    function regenerateEmployeeCache()
    {
        $queueName = 'cacheRegenerate_queue';
        $payload = [
            'type' => ['employees','all_employee_short_desc'],
        ];
        \Illuminate\Support\Facades\Queue::connection('rabbitmq')->push(
            new \App\Jobs\RabbitMQJob($payload, $queueName),
            '',
            $queueName
        );
    }
}



// Old ERP (mbw_erp) lookup codes for type = marital_status. Widowed has no code there yet.
if (!defined('OLD_ERP_MARITAL_STATUS')) {
    define('OLD_ERP_MARITAL_STATUS', [
        'Single'   => 58,
        'Married'  => 59,
        'Divorced' => 60,
        'Widowed' => 61,
    ]);
}

if (!function_exists('old_erp_marital_status'))
{
    /**
     * Map employee_basic_information.marital_status (enum text) to the old ERP lookup code
     * for the old ERP employee API. Returns null when there is no code (e.g. Widowed),
     * so the caller can leave the field out instead of sending a wrong value.
     */
    function old_erp_marital_status(?string $value): ?int
    {
        return OLD_ERP_MARITAL_STATUS[ucfirst(strtolower(trim((string) $value)))] ?? null;
    }
}

if (!function_exists('old_erp_id_to_text'))
{
    /**
     * The old ERP employee API keeps some fields as text where the new app keeps an id
     * (occupation, bank, bank branch). Returns the text for the id from $table.$column,
     * or null when the id is empty / unknown, so null is sent to the API.
     */
    function old_erp_id_to_text(string $table, $id, string $column = 'name'): ?string
    {
        if (empty($id)) {
            return null;
        }
        $text = \Illuminate\Support\Facades\DB::table($table)->where('id', $id)->value($column);
        return $text === null || trim($text) === '' ? null : $text;
    }
}

if (!function_exists('old_erp_occupation_name'))
{
    // father_occupation / mother_occupation <- employee_basic_information.*_occupation_id
    function old_erp_occupation_name($occupationId): ?string
    {
        return old_erp_id_to_text('occupations', $occupationId);
    }
}

if (!function_exists('old_erp_bank_name'))
{
    // bank <- employee_official_information.bank_name_id
    function old_erp_bank_name($bankNameId): ?string
    {
        return old_erp_id_to_text('bank_names', $bankNameId);
    }
}

if (!function_exists('old_erp_bank_branch_name'))
{
    // bank_branch <- employee_official_information.branch_name_id
    function old_erp_bank_branch_name($branchNameId): ?string
    {
        return old_erp_id_to_text('bank_branches', $branchNameId, 'branch_name');
    }
}

if (!function_exists('old_erp_text'))
{
    // plain text fields (e.g. bank_ac_no <- employee_official_information.bank_account_no): blank -> null
    function old_erp_text($value): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }
}

if (!function_exists('old_erp_national_id_no'))
{
    // NID or birth certificate no, whichever the employee is marked to have; the old ERP keeps one field
    function old_erp_national_id_no($basic): ?string
    {
        $nid = old_erp_text($basic->nid_no);
        $birthCertificate = old_erp_text($basic->birth_certificate_no);
        if ((int) $basic->birth_certificate_required === 1 && (int) $basic->nid_required !== 1) {
            return $birthCertificate ?? $nid;
        }
        return $nid ?? $birthCertificate;
    }
}

if (!function_exists('sql_date'))
{
    // Y-m-d, or null for empty / 0000-00-00 / unparsable values
    function sql_date($value): ?string
    {
        if (empty($value) || $value === '0000-00-00') {
            return null;
        }
        $ts = strtotime($value);
        return $ts === false ? null : date('Y-m-d', $ts);
    }
}

if (!function_exists('old_erp_sync_enabled'))
{
    /**
     * Per-resource old ERP sync switch: business_settings SYNC_STATUS row with
     * setting_name = the resource (apiEmployees, apiLeaves, ...), value 1 = on, 0 = off.
     * No row = on. Read from the DB every time, so a change works at once.
     */
    function old_erp_sync_enabled(string $resource): bool
    {
        return \Illuminate\Support\Facades\DB::table('business_settings')
            ->where('settings_key', 'SYNC_STATUS')
            ->where('setting_name', $resource)
            ->whereNull('deleted_at')
            ->value('value') !== '0';
    }
}

//... SSD-Security (2) and SSD-Driver (3): the employee type and probation have no effect, every employee gets leave
//... as a regular does, from the joining date (HR, 2027-01-02). hr-admin-backend app/helpers.php has the same list
// ponytail: policy ids fixed in code; add a leave_policies column and a policy form checkbox if HR makes more such policies
if (!function_exists('leavePolicyIgnoresType')) {
    function leavePolicyIgnoresType($leavePolicyId): bool
    {
        return in_array((int) $leavePolicyId, [2, 3], true);
    }
}
