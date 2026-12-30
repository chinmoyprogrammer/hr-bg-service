<?php

namespace App\Jobs;

use App\Models\EmployeeOfficialInformation;
use App\Models\EmployeeWeekendDays;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;



class InsertWeekendHolidaysJob extends Job implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    protected array $payload;

    public function __construct(array $payload)
    {
        $this->payload = $payload;
        $this->connection = 'rabbitmq';
        $this->queue = 'insertWeekendHolidays_queue';
    }

    public function handle(): void
    {
        
        /*
         * Payload inputs
         *
         * Example payload:
         * [
         *   'year' => 2026,
         *   'holiday_type_id' => 8,
         *   'employee_user_ids' => [101, 102] // optional
         * ]
         */
        //Log::info('InsertWeekendHolidaysJob started', ['payload' => $this->payload]);
        $year = (int) ($this->payload['year'] ?? (int) date('Y'));
        $weekendHolidayTypeId = (int) ($this->payload['holiday_type_id'] ?? 8);
        $employeeIds = $this->payload['employee_user_ids'] ?? null;
        $employeeIds = is_array($employeeIds) ? array_values(array_filter($employeeIds)) : [];

        $systemUserId = (int) env('SYSTEM_USER_ID', 566);
        $now = date('Y-m-d H:i:s');

        /*
         * Load employees with weekend rules.
         * `hasWeekendDays` can contain multiple weekend definitions per employee.
         */
        $employeesQuery = EmployeeOfficialInformation::with(['hasWeekendDays' => function ($query) {
            $query->whereNull('deleted_at')->whereNull('deleted_by');
        }]);
        if (!empty($employeeIds)) {
            $employeesQuery->whereIn('employee_user_id', $employeeIds);
        }
        $employees = $employeesQuery->get();

        $start = Carbon::parse(sprintf('%04d-01-01', $year))->startOfDay();
        $end = Carbon::parse(sprintf('%04d-12-31', $year))->endOfDay();

        /*
         * Build insert rows in-memory (deduped by employee/date/type).
         */
        $rowsByKey = [];
        $keptIds = [];   // weekend rows left untouched
        $weekendsByEmployee = []; // [employee => [date => true]], kept ones included
        foreach ($employees as $employee) {
            $empUserId = (int) $employee->employee_user_id;
            [$dates, $kept] = $this->weekendsOfYear($employee, $start, $end, $weekendHolidayTypeId);
            array_push($keptIds, ...$kept->pluck('id'));
            $weekendsByEmployee[$empUserId] = array_fill_keys($kept->whereNull('deleted_at')->pluck('date')->merge($dates)->all(), true);

            foreach ($dates as $dateStr) {
                $rowsByKey[$dateStr . '|' . $weekendHolidayTypeId . '|' . $empUserId] = $this->buildHolidayRow([
                    'employee_user_id' => $empUserId,
                    'name' => 'Weekend',
                    'date' => $dateStr,
                    'holiday_type_id' => $weekendHolidayTypeId,
                    'recurring' => 0,
                    'recurring_rule' => null,
                    'description' => null,
                    'created_user_id' => $systemUserId,
                    'created_at' => $now,
                ]);
            }
        }

        /*
         * Public holidays: assign to every in-scope employee.
         * - If `employeeIds` is provided: assign to those employees only.
         * - If empty: assign to ALL loaded employees.
         */
        //Log::info('Inserting public holidays for year ',[$employeeIds]);

        $globalHolidayRows = $this->buildGlobalPublicHolidayRows($year, $systemUserId, $now);

        foreach ($globalHolidayRows as $globalRow) {
            foreach ($employees as $employee) {
                $empUserId = (int) $employee->employee_user_id;
                $empRow = $globalRow;
                $empRow['employee_user_id'] = $empUserId;
                $key = $globalRow['date'] . '|' . $globalRow['holiday_type_id'] . '|' . $empUserId;
                $rowsByKey[$key] = $empRow;
            }
        }

        /*
         * Delete old data of the given year, then insert the newly generated rows.
         *
         * - If `employee_user_ids` is provided: delete rows for those employees only.
         * - If not provided: delete all rows for that year (including global rows).
         */
        DB::transaction(function () use ($year, $employeeIds, $rowsByKey, $keptIds, $weekendsByEmployee) {
            // Delete public holidays stored as global (employee_user_id IS NULL) for the year.
            DB::table('holidays')
                ->where('year', $year)
                ->whereNull('employee_user_id')
                ->delete();

            // Delete per-employee holidays for the year.
            // - If specific employees: delete all their holidays (any holiday_type_id).
            // - If no employees specified: delete ALL rows for the year.
            // - Weekends before a changed alternate start date stay (weekendsOfYear).
            $deleteQuery = DB::table('holidays')->where('year', $year)->whereNotIn('id', $keptIds);
            if (!empty($employeeIds)) {
                $deleteQuery->whereIn('employee_user_id', $employeeIds);
            }
            $deleteQuery->delete();

            $rows = array_values($rowsByKey);
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('holidays')->insert($chunk);
            }
            
            // Calculate and insert working days
            $this->calculateAndInsertWorkingDays($year, $employeeIds, $rowsByKey, $weekendsByEmployee);
        });
    }

    /*
     * An alternate weekend counts from its start date, so a changed start date must not move the weekends before it.
     * - Weekends the year already has before the start date stay as they are (also the ones taken off on purpose).
     * - If it has none yet (1 January run), those days follow the setup the employee had before the change.
     * Returns [dates to insert, holidays rows to leave alone].
     */
    private function weekendsOfYear($employee, Carbon $start, Carbon $end, int $weekendHolidayTypeId): array
    {
        $rules = $employee->hasWeekendDays;
        $dates = $this->datesOfRules($rules, $employee, $start, $end);
        $from = (string) $rules->where('is_alternated', 1)->max('alternate_starting_date'); // the form allows one alternate day
        if ($from <= $start->toDateString()) {
            return [$dates, collect()];
        }

        $after = array_filter($dates, fn ($d) => $d >= $from);
        $kept = DB::table('holidays')->where('employee_user_id', $employee->employee_user_id)->where('holiday_type_id', $weekendHolidayTypeId)
            ->where('year', $start->year)->where('date', '<', $from)->get(['id', 'date', 'deleted_at']);
        if ($kept->isNotEmpty()) {
            return [$after, $kept];
        }

        $previous = $this->rulesBefore($rules, $employee, $from);
        if ($previous->isEmpty()) {
            return [$dates, $kept];
        }
        $before = array_filter($this->datesOfRules($previous, $employee, $start, $end), fn ($d) => $d < $from);

        return [array_merge($before, $after), $kept];
    }

    /*
     * The setup in force when the current one was saved: the newest earlier save whose own start date had come.
     * A start date replaced before it came (a typo corrected the same day) never counted. All rows of one save share created_at.
     */
    private function rulesBefore($rules, $employee, string $from)
    {
        $savedAt = (string) $rules->max('created_at');

        return EmployeeWeekendDays::where('employee_user_id', $employee->employee_user_id)->whereNotNull('deleted_at')
            ->where('created_at', '<', $savedAt)->orderByDesc('created_at')->get()->groupBy('created_at')
            ->first(fn ($save) => $save->where('is_alternated', 1)->every(fn ($rule) => (string) $rule->alternate_starting_date < $from
                && (string) $rule->alternate_starting_date <= substr($savedAt, 0, 10))) ?? collect();
    }

    private function datesOfRules($rules, $employee, Carbon $start, Carbon $end): array
    {
        $dates = [];
        foreach ($rules as $rule) {
            $isAlternated = (int) ($rule->is_alternated ?? 0) === 1;
            $altStart = Carbon::parse($rule->alternate_starting_date ?: $employee->joining_date)->startOfDay();
            foreach ($this->generateWeekendDates($start, $end, (int) $rule->php_week_day_code, $isAlternated, $altStart) as $date) {
                $dates[$date->toDateString()] = true;
            }
        }

        return array_keys($dates);
    }

    /*
     * Weekend date generator (supports alternated weekends with an optional starting date).
     *
     * - `$dow` is PHP/Carbon dayOfWeek (0=Sunday .. 6=Saturday).
     * - If alternated: include every other week; phase can restart from `$altStart`.
     */
    private function generateWeekendDates(Carbon $start, Carbon $end, int $dow, bool $isAlternated, ?Carbon $altStart): array
    {
        $first = $start->copy();
        while ((int) $first->dayOfWeek !== $dow) {
            $first->addDay();
        }

        if (!$isAlternated) {
            $dates = [];
            for ($d = $first->copy(); $d->lte($end); $d->addWeek()) {
                $dates[] = $d->copy();
            }
            return $dates;
        }

        $altStart = $altStart ?: $start->copy();
        $altStartDow = $altStart->copy();
        while ((int) $altStartDow->dayOfWeek !== $dow) {
            $altStartDow->addDay();
        }

        $dates = [];
        for ($d = $first->copy(); $d->lte($end); $d->addWeek()) {
            if ($d->lt($altStart)) {
                $weeks = $first->diffInWeeks($d);
                if (($weeks % 2) === 0) {
                    $dates[] = $d->copy();
                }
                continue;
            }

            $weeks = $altStartDow->diffInWeeks($d);
            if (($weeks % 2) === 0) {
                $dates[] = $d->copy();
            }
        }

        return $dates;
    }

    /*
     * Read holiday_types.day_month_collection and produce global holiday rows for the year.
     *
     * Supported formats for day_month_collection:
     * - JSON array: [{"date":"01-01","description":"New Year"}, ...]
     * - JSON array: ["01-01","02-21", ...]
     * - Plain string: 01-01, 02-21 (comma/space/newline separated)
     */
    private function buildGlobalPublicHolidayRows(int $year, int $systemUserId, string $now): array
    {
        $types = DB::table('holiday_types')
            ->select(['id', 'title', 'day_month_collection'])
            ->whereNotNull('day_month_collection')
            ->whereRaw('TRIM(day_month_collection) <> ""')
            ->whereNull('deleted_at') // not by status: a year's lists are saved with status 0 before the year starts
            ->where('for_year', $year)
            ->get();

            // dd('types',$types);
        if ($types->isEmpty()) {
            Log::warning('No holiday types found for year ' . $year . ' (InsertWeekendHolidaysJob)');
            return [];
        }

        $rows = [];
        foreach ($types as $t) {

            $items = $this->parseDayMonthCollection($t->day_month_collection);
            foreach ($items as $item) {
                $mmdd = $item['date'] ?? null;
                // dd('items',is_string($mmdd));
                $description = $item['description'] ?? null;
                // if (trim($mmdd) === '' || $mmdd === 'null') {
                //     continue;
                // }

                //$dateStr = $this->toYearDateString($year, $mmdd);
                // if (!$dateStr) {
                //     continue;
                // }
                

                $rows[] = $this->buildHolidayRow([
                    'employee_user_id' => null,
                    'name' => (string) $t->title,
                    'date' => $mmdd,
                    'holiday_type_id' => (int) $t->id,
                    'recurring' => 1,
                    'recurring_rule' => 'Yearly',
                    'description' => $description,
                    'created_user_id' => $systemUserId,
                    'created_at' => $now,
                ]);
            }
        }
        // dd($rows);
        return $rows;
    }

    private function parseDayMonthCollection(mixed $raw): array
    {
        $items = [];

        if (is_string($raw)) {
            $trim = trim($raw);
            if ($trim === '' || strtolower($trim) === 'null') {
                return [];
            }

            $decoded = json_decode($trim, true);
            if (is_array($decoded)) {
                foreach ($decoded as $entry) {
                    if (is_array($entry)) {
                        $items[] = [
                            'date' => $entry['date'] ?? null,
                            'description' => $entry['description'] ?? null,
                        ];
                        continue;
                    }
                    if (is_string($entry)) {
                        $items[] = ['date' => $entry, 'description' => null];
                    }
                }
                return $items;
            }

            $norm = str_replace(['[', ']', '"'], '', $trim);
            $parts = preg_split('/[\s,\n\r]+/', $norm);
            foreach ($parts as $p) {
                $p = trim((string) $p);
                if ($p !== '') {
                    $items[] = ['date' => $p, 'description' => null];
                }
            }
            return $items;
        }

        if (is_array($raw)) {
            foreach ($raw as $entry) {
                if (is_array($entry)) {
                    $items[] = [
                        'date' => $entry['date'] ?? null,
                        'description' => $entry['description'] ?? null,
                    ];
                    continue;
                }
                if (is_string($entry)) {
                    $items[] = ['date' => $entry, 'description' => null];
                }
            }
        }

        return $items;
    }

    private function toYearDateString(int $year, string $mmdd): ?string
    {
        $s = str_replace(' ', '', $mmdd);
        $s = str_replace('/', '-', $s);
        if (preg_match('/^\d{2}-\d{2}$/', $s) !== 1) {
            return null;
        }

        [$mm, $dd] = explode('-', $s);
        $dateStr = sprintf('%04d-%02d-%02d', $year, (int) $mm, (int) $dd);

        try {
            Carbon::parse($dateStr);
            return $dateStr;
        } catch (\Throwable) {
            return null;
        }
    }

    private function buildHolidayRow(array $data): array
    {
        $date = Carbon::parse($data['date']);

        return [
            'employee_user_id' => $data['employee_user_id'],
            'name' => $data['name'],
            'day' => (int) $date->format('d'),
            'month' => (int) $date->format('m'),
            'year' => (int) $date->format('Y'),
            'date' => $data['date'],
            'holiday_type_id' => (int) $data['holiday_type_id'],
            'recurring' => (int) ($data['recurring'] ?? 0),
            'recurring_rule' => $data['recurring_rule'] ?? null,
            'description' => $data['description'] ?? null,
            'status' => 'Active',
            'created_user_id' => (int) ($data['created_user_id'] ?? 1),
            'updated_user_id' => null,
            'created_at' => $data['created_at'] ?? date('Y-m-d H:i:s'),
        ];
    }
    
    private function calculateAndInsertWorkingDays(int $year, ?array $employeeIds, array $rowsByKey, array $allWeekends): void
    {
        $systemUserId = (int) env('SYSTEM_USER_ID', 566);
        $now = date('Y-m-d H:i:s');
        
        // Get all employees (or filtered ones)
        $employeesQuery = EmployeeOfficialInformation::with(['hasWeekendDays' => function ($query) {
            $query->whereNull('deleted_at')->whereNull('deleted_by');
        }]);
        
        if (!empty($employeeIds)) {
            $employeesQuery->whereIn('employee_user_id', $employeeIds);
        }
        
        $employees = $employeesQuery->get();
        
        // Preprocess all holidays from rowsByKey.
        // NOTE: Public holidays are now stored with an explicit employee_user_id
        // (expanded per-employee before insert), so the legacy global-null
        // expansion path is no longer needed and has been removed.
        $allHolidays = [];
        foreach ($rowsByKey as $row) {
            $dateKey = $row['date'];
            $empId = $row['employee_user_id'];

            // Legacy guard: if any row still carries a null employee_user_id
            // (e.g. from an unfinished old run), skip it silently rather than
            // assigning it to every employee here. All valid rows produced by
            // this job always have employee_user_id populated.
            if ($empId === null) {
                continue;
            }

            $allHolidays[$empId][$dateKey] = true;
        }
        
        // Weekends left untouched are not in $rowsByKey (holidays_count counts weekends too)
        foreach ($allWeekends as $empId => $dates) {
            $allHolidays[$empId] = ($allHolidays[$empId] ?? []) + $dates;
        }
        
        // Now calculate for each month
        $workingDayRows = [];
        
        for ($month = 1; $month <= 12; $month++) {
            $firstDay = Carbon::createFromDate($year, $month, 1);
            $lastDay = $firstDay->copy()->endOfMonth();
            $totalDays = $lastDay->daysInMonth;
            
            foreach ($employees as $employee) {
                $empId = $employee->employee_user_id;
                $empHolidays = $allHolidays[$empId] ?? [];
                $empWeekends = $allWeekends[$empId] ?? [];
                
                $holidaysCount = 0;
                $weekendsCount = 0;
                $combinedOffDays = [];
                
                // Calculate holidays and weekends for this month
                for ($day = 1; $day <= $totalDays; $day++) {
                    $dateStr = sprintf('%04d-%02d-%02d', $year, $month, $day);
                    $isHoliday = isset($empHolidays[$dateStr]);
                    $isWeekend = isset($empWeekends[$dateStr]);
                    
                    if ($isHoliday) {
                        $holidaysCount++;
                        $combinedOffDays[$dateStr] = true;
                    }
                    if ($isWeekend) {
                        $weekendsCount++;
                        $combinedOffDays[$dateStr] = true;
                    }
                }
                
                $workingDaysCount = $totalDays - count($combinedOffDays);
                
                $workingDayRows[] = [
                    'employee_user_id' => $empId,
                    'year' => $year,
                    'month' => $month,
                    'total_days' => $totalDays,
                    'holidays_count' => $holidaysCount,
                    'weekends_count' => $weekendsCount,
                    'working_days_count' => $workingDaysCount,
                    'created_user_id' => $systemUserId,
                    'created_at' => $now
                ];
            }
        }
        
        // Delete old working days for the year and insert new ones
        $deleteQuery = DB::table('working_days')->where('year', $year);
        if (!empty($employeeIds)) {
            $deleteQuery->whereIn('employee_user_id', $employeeIds);
        }
        $deleteQuery->delete();
        
        // Insert new working days
        foreach (array_chunk($workingDayRows, 500) as $chunk) {
            DB::table('working_days')->insert($chunk);
        }
    }
}
