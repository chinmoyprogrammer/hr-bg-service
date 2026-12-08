<?php

namespace App\Jobs;

use Illuminate\Support\Facades\DB;

/**
 * Manual (re)post of one branch's salary journal voucher to the old ERP (/apiSalaryJournal/create,
 * or update when the voucher is already there), for a month whose final salary already exists.
 * Final generate posts it itself (hr-admin-backend ApiIntegrationController::syncSalaryJournalToOldErp);
 * this is for a branch it could not post then, or a re-post.
 *
 * POST /publish-rabbitmq {"queue": "oldErpSalaryJournalSync_queue", "payload": {"year": 2026, "month": 11, "branch_id": 7}}
 * action_by (users.id = old employees.id) defaults to the user who finalized the branch.
 *
 * Same totals as syncSalaryJournalToOldErp(); external_id = SAL-YYYY-MM-<branch_id>.
 * ponytail: head mapping duplicated in hr-admin-backend ApiIntegrationController, change both together
 * Log: storage/logs/old-erp-salary-journal-sync-YYYY-MM-DD.log
 */
class OldErpSalaryJournalSyncJob extends Job
{
    use OldErpApi;

    private const RESOURCE    = 'apiSalaryJournal';
    private const LOG_CHANNEL = 'old_erp_salary_journal_sync';

    private const ABSENCE_HEADS = [15, 16, 19];
    private const HEAD_FIELDS = [
        20 => 'current_month',
        18 => 'long_term',
        13 => 'meal',
        23 => 'meal',
        11 => 'ait',
        14 => 'damarage',
        21 => 'deduct_pf',
        12 => 'pf_amount',
    ];

    protected array $payload;
    private string $subject = '';

    public function __construct(array $payload = [])
    {
        $this->payload = $payload;
    }

    public function handle(): void
    {
        $month    = (int) ($this->payload['month'] ?? 0);
        $year     = (int) ($this->payload['year'] ?? 0);
        $branchId = (int) ($this->payload['branch_id'] ?? 0);
        $period   = sprintf('%04d-%02d', $year, $month);
        $this->subject = "salary {$period} branch {$branchId}";
        if ($this->syncDisabled()) {
            return;
        }

        $sheets = DB::table('payroll_salary_sheet as s')
            ->where('s.month', $month)
            ->where('s.year', $year)
            ->where('s.branch_id', $branchId)
            ->whereNull('s.deleted_at');

        $sum = (clone $sheets)->selectRaw('COUNT(*) n, MIN(s.created_user_id) finalized_by, SUM(s.total_earning) gross,
                SUM(s.net_salary_payable) net, SUM(s.cash_payable) cash, SUM(COALESCE(s.bank_payable, 0) + COALESCE(s.mfs_payable, 0)) bank')->first();
        if (!$sum->n || (float) $sum->gross <= 0) {
            $this->log('warning', 'skipped: no final salary sheet with gross > 0');
            return;
        }

        $heads = (clone $sheets)
            ->join('payroll_salary_sheet_heads as h', 'h.salary_sheet_id', '=', 's.id')
            ->whereNull('h.deleted_at')
            ->where('h.is_earning', 0)
            ->groupBy('h.head_id')
            ->selectRaw('h.head_id, SUM(h.value) v')
            ->pluck('v', 'head_id');

        $body = array_fill_keys(array_unique(self::HEAD_FIELDS), 0.0) + ['other_deduction' => 0.0];
        $absence = 0.0;
        foreach ($heads as $headId => $value) {
            if (in_array((int) $headId, self::ABSENCE_HEADS, true)) {
                $absence += (float) $value;
            } else {
                $body[self::HEAD_FIELDS[$headId] ?? 'other_deduction'] += (float) $value;
            }
        }

        $externalId = "SAL-{$period}-{$branchId}";
        $body = array_map(fn ($v) => round($v, 2), $body) + [
            'action_by_emp_id' => (int) ($this->payload['action_by'] ?? $sum->finalized_by),
            'external_id'      => $externalId,
            'branch_id'        => $branchId,
            'month'            => $period,
            'gross_salary'     => round((float) $sum->gross, 2),
            'gross_payable'    => round((float) $sum->gross - $absence, 2),
            'net_salary'       => round((float) $sum->net, 2),
            'cash_salary'      => round((float) $sum->cash, 2),
            'bank_salary'      => round((float) $sum->bank, 2),
        ];

        $exists = $this->get(['external_id' => $externalId]) !== null;
        $this->post($exists ? 'update' : 'create', $exists ? ['external_id' => $externalId] : [], $body);
    }

    private function logSubject(): string
    {
        return $this->subject;
    }
}
