<?php

namespace Tests;

use App\Jobs\InsertWeekendHolidaysJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// A changed alternate start date must not move the weekends before it. In-memory sqlite only.
class WeekendStartDateChangeTest extends TestCase
{
    use TrackingDatabase;

    private const FRIDAY = 5;
    private const SATURDAY = 6;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useTrackingDatabase();
        $tables = [
            'employee_official_information' => 'employee_user_id emp_code joining_date deleted_at',
            'employee_weekend_days' => 'employee_user_id php_week_day_code is_alternated alternate_starting_date created_at deleted_by deleted_at',
            'holiday_types' => 'title status for_year day_month_collection deleted_at',
            'holidays' => 'employee_user_id name day month year date holiday_type_id recurring recurring_rule description status created_user_id updated_user_id created_at deleted_by deleted_at',
            'working_days' => 'employee_user_id year month total_days holidays_count weekends_count working_days_count created_user_id created_at',
        ];
        foreach ($tables as $name => $columns) {
            Schema::create($name, function ($t) use ($columns) {
                $t->increments('id');
                foreach (explode(' ', $columns) as $c) {
                    $t->string($c)->nullable();
                }
            });
        }
        DB::table('employee_official_information')->insert(['employee_user_id' => 1, 'emp_code' => 'E1', 'joining_date' => '2020-01-01']);
    }

    // what EmployeeController does on save: old setup soft-deleted, new one inserted; Friday every week + alternate Saturday
    private function save(string $savedAt, ?string $alternateFrom): void
    {
        DB::table('employee_weekend_days')->update(['deleted_at' => $savedAt, 'deleted_by' => 9]);
        DB::table('employee_weekend_days')->insert(['employee_user_id' => 1, 'php_week_day_code' => self::FRIDAY, 'is_alternated' => 0, 'created_at' => $savedAt]);
        if ($alternateFrom) {
            DB::table('employee_weekend_days')->insert(['employee_user_id' => 1, 'php_week_day_code' => self::SATURDAY, 'is_alternated' => 1,
                'alternate_starting_date' => $alternateFrom, 'created_at' => $savedAt]);
        }
        DB::table('holidays')->where('date', '>=', max(substr($savedAt, 0, 4) . '-01-01', (string) $alternateFrom))
            ->whereNull('deleted_at')->update(['deleted_at' => $savedAt, 'deleted_by' => 9]);
    }

    private function generate(int $year, ?array $ids = null): void
    {
        (new InsertWeekendHolidaysJob(['year' => $year] + ($ids ? ['employee_user_ids' => $ids] : [])))->handle();
    }

    private function days(int $dow, string $from, string $to): array
    {
        return DB::table('holidays')->where('holiday_type_id', 8)->whereNull('deleted_at')->whereBetween('date', [$from, $to])->orderBy('date')
            ->pluck('date')->filter(fn ($d) => (int) date('w', strtotime($d)) === $dow)->map(fn ($d) => substr($d, 5))->values()->all();
    }

    public function testSequenceContinuesOverTheYearEnd(): void
    {
        $this->save('2026-11-05 10:00:00', '2026-09-05');
        $this->generate(2026);
        $this->generate(2027);
        $this->assertSame(['12-12', '12-26', '01-09', '01-23'], $this->days(self::SATURDAY, '2026-12-06', '2027-01-31'));
    }

    public function testChangedStartDateMovesOnlyTheWeekendsFromThatDate(): void
    {
        $this->save('2026-11-05 10:00:00', '2026-09-05');
        $this->generate(2027);
        DB::table('holidays')->where('date', '2027-01-15')->update(['deleted_at' => '2027-01-17', 'deleted_by' => 566]); // taken off by the sandwich rule
        $before = DB::table('holidays')->where('date', '<', '2027-03-13')->orderBy('id')->get()->all();

        $this->save('2027-03-01 10:00:00', '2027-03-13'); // the other Saturdays from 13 March
        $this->generate(2027, [1]);

        $this->assertEquals($before, DB::table('holidays')->where('date', '<', '2027-03-13')->orderBy('id')->get()->all());
        $this->assertSame(['02-06', '02-20', '03-06', '03-13', '03-27', '04-10'], $this->days(self::SATURDAY, '2027-02-01', '2027-04-15'));
        $this->assertCount(52, $this->days(self::FRIDAY, '2027-01-01', '2027-12-31')); // 53 Fridays, one taken off
        $this->assertSame(1, DB::table('holidays')->where('date', '2027-04-10')->count());

        // saving the employee again (a phone number) or running the whole year again changes nothing
        $all = $this->days(self::SATURDAY, '2027-01-01', '2027-12-31');
        $this->save('2027-05-01 10:00:00', '2027-03-13');
        $this->generate(2027, [1]);
        $this->generate(2027);
        $this->assertSame($all, $this->days(self::SATURDAY, '2027-01-01', '2027-12-31'));
        $this->assertCount(52, $this->days(self::FRIDAY, '2027-01-01', '2027-12-31'));

        // working days follow the kept weekends: January has 4 of its 5 Fridays + 2 Saturdays
        $january = DB::table('working_days')->where('month', 1)->first();
        $this->assertSame(['6', '6', '25'], [(string) $january->weekends_count, (string) $january->holidays_count, (string) $january->working_days_count]);
        $this->assertSame(12, DB::table('working_days')->count());
    }

    public function testStartDateSetInDecemberForTheNextYear(): void
    {
        $this->save('2026-11-05 10:00:00', '2026-09-05'); // 9 and 23 January are off
        $this->generate(2026);
        $december = $this->days(self::SATURDAY, '2026-01-01', '2026-12-31');
        $this->save('2026-12-30 10:00:00', '2027-01-02'); // typo, corrected below before it came
        $this->generate(2026, [1]);
        $this->save('2026-12-30 10:05:00', '2027-02-13');
        $this->generate(2026, [1]);
        $this->save('2026-12-31 09:00:00', '2027-02-13'); // saved again
        $this->generate(2026, [1]);
        $this->assertSame($december, $this->days(self::SATURDAY, '2026-01-01', '2026-12-31'));

        $this->generate(2027);
        $this->assertSame(['01-09', '01-23', '02-06', '02-13', '02-27'], $this->days(self::SATURDAY, '2027-01-01', '2027-03-05'));
        $this->assertCount(53, $this->days(self::FRIDAY, '2027-01-01', '2027-12-31'));
    }

    public function testAlternateAddedDuringTheYearAddsNoEarlierSaturdays(): void
    {
        $this->save('2026-11-05 10:00:00', null);
        $this->generate(2027);
        $this->save('2027-06-01 10:00:00', '2027-06-05');
        $this->generate(2027, [1]);
        $this->assertSame(['06-05', '06-19'], $this->days(self::SATURDAY, '2027-01-01', '2027-06-30'));
        $this->assertCount(53, $this->days(self::FRIDAY, '2027-01-01', '2027-12-31'));
    }
}
