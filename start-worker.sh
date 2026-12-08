#!/bin/sh
set -e

# Configurable via environment; sensible defaults provided
QUEUES="${HR_BG_WORKER_QUEUES:-processTempData_queue,processManualData_queue,insertWeekendHolidays_queue,processTempSalary_queue,processRealSalary_queue,absentAdjustmentWithLeave_queue,sendBulkSMS_queue,sendBulkSMSToMultiUserOneSMS_queue,recalculateAttendance_queue,employeeDeactivation_queue,createDeviceUserByEmpCode_queue,confirmProvisionalEmployees_queue,recalculateSelectedAttendanceData_queue,syncRosterAssignments_queue,fiscalYearClosing_queue,cacheRegenerate_queue,processSandwichedHolidays_queue,activatePfPolicy_queue,employeeTransferApply_queue,schedulerRegistry_queue}"
SLEEP="${HR_BG_WORKER_SLEEP:-1}"
TRIES="${HR_BG_WORKER_TRIES:-3}"
# Seconds to wait before attempt 2, 3, ...
BACKOFF="${HR_BG_WORKER_BACKOFF:-30,120,600}"
# Enforced via pcntl; jobs can override with public $timeout
TIMEOUT="${HR_BG_WORKER_TIMEOUT:-300}"
MAX_JOBS="${HR_BG_WORKER_MAX_JOBS:-100}"
STOP_WHEN_EMPTY="${HR_BG_WORKER_STOP_WHEN_EMPTY:-0}"
TRIGGER_ENABLED="${HR_BG_TRIGGER_ENABLED:-1}"
TRIGGER_QUEUES="${HR_BG_TRIGGER_QUEUES:-processTempData_trigger_queue,employeeDeactivation_trigger_queue,insertWeekendHolidays_trigger_queue,confirmProvisionalEmployees_trigger_queue,syncRosterAssignments_trigger_queue,fiscalYearClosing_trigger_queue,cacheRegenerate_trigger_queue,processSandwichedHolidays_trigger_queue,activatePfPolicy_trigger_queue,employeeTransferApply_trigger_queue,schedulerRegistry_trigger_queue}"

cd /var/www/html

if [ "$TRIGGER_ENABLED" = "1" ] || [ "$TRIGGER_ENABLED" = "true" ]; then
  (
    while true; do
      echo "[trigger] starting: queues=$TRIGGER_QUEUES"
      set +e
      php -d opcache.enable_cli=0 artisan rabbitmq:consume-triggers --queues="$TRIGGER_QUEUES" --no-interaction -vvv
      EXIT_CODE=$?
      set -e
      echo "[trigger] exited code=$EXIT_CODE; restarting in 2s..."
      sleep 2
    done
  ) &
fi

# Old ERP loan + late consider + attendance sync call a remote server: its own loop, so a slow or down old ERP
# never delays the jobs above. 5 tries over ~42 min, then failed_jobs (queue:retry).
OLD_ERP_SYNC_ENABLED="${HR_BG_OLD_ERP_SYNC_ENABLED:-1}"
if [ "$OLD_ERP_SYNC_ENABLED" = "1" ] || [ "$OLD_ERP_SYNC_ENABLED" = "true" ]; then
  (
    while true; do
      echo "[old-erp-sync] starting: queue=oldErpLoanSync_queue,oldErpLateConsiderSync_queue,oldErpHolidaySync_queue,oldErpAttendanceSync_queue,oldErpSalarySetupSync_queue,oldErpSalaryJournalSync_queue"
      set +e
      php -d opcache.enable_cli=0 artisan queue:work rabbitmq \
        --queue=oldErpLoanSync_queue,oldErpLateConsiderSync_queue,oldErpHolidaySync_queue,oldErpAttendanceSync_queue,oldErpSalarySetupSync_queue,oldErpSalaryJournalSync_queue \
        --sleep=1 --tries=5 --backoff=30,120,600,1800 --timeout=120 --max-jobs=100 \
        --no-interaction -vvv
      EXIT_CODE=$?
      set -e
      echo "[old-erp-sync] exited code=$EXIT_CODE; restarting in 2s..."
      sleep 2
    done
  ) &
  # Catch-up for missed messages (worker down, retries used up): re-syncs records changed in the
  # last 7 days. ponytail: can race the worker on the same record -> one refused, logged POST; next run fixes it.
  (
    while true; do
      set +e
      php -d opcache.enable_cli=0 artisan old-erp:resync --days="${HR_BG_OLD_ERP_RESYNC_DAYS:-7}" --no-interaction
      set -e
      sleep "${HR_BG_OLD_ERP_RESYNC_EVERY:-86400}"
    done
  ) &
fi

# Gateway audit log consumer (audit.requests -> mbw_audit.api_audit_logs), own loop so it never waits on jobs
AUDIT_ENABLED="${HR_BG_AUDIT_ENABLED:-1}"
if [ "$AUDIT_ENABLED" = "1" ] || [ "$AUDIT_ENABLED" = "true" ]; then
  (
    while true; do
      set +e
      php -d opcache.enable_cli=0 artisan audit:consume --no-interaction
      set -e
      echo "[audit] exited; restarting in 5s..."
      sleep 5
    done
  ) &
fi

# Job tracking watchdog: missed schedules, dead/overrunning runs, stuck queues, silent heartbeats
WATCHDOG_ENABLED="${HR_BG_WATCHDOG_ENABLED:-1}"
if [ "$WATCHDOG_ENABLED" = "1" ] || [ "$WATCHDOG_ENABLED" = "true" ]; then
  (
    while true; do
      set +e
      php -d opcache.enable_cli=0 artisan jobs:watchdog --no-interaction
      set -e
      sleep "${HR_BG_WATCHDOG_EVERY:-60}"
    done
  ) &
fi

while true; do
  echo "[worker] starting: queues=$QUEUES sleep=$SLEEP tries=$TRIES backoff=$BACKOFF timeout=$TIMEOUT"
  STOP_FLAG=""
  if [ "$STOP_WHEN_EMPTY" = "1" ] || [ "$STOP_WHEN_EMPTY" = "true" ]; then
    STOP_FLAG="--stop-when-empty"
  fi

  set +e
  php -d opcache.enable_cli=0 artisan queue:work rabbitmq \
    --queue="$QUEUES" \
    --sleep="$SLEEP" \
    --tries="$TRIES" \
    --backoff="$BACKOFF" \
    --timeout="$TIMEOUT" \
    --max-jobs="$MAX_JOBS" \
    $STOP_FLAG \
    --no-interaction -vvv
  EXIT_CODE=$?
  set -e

  echo "[worker] exited code=$EXIT_CODE; restarting in 2s..."
  sleep 2
done
