<?php

namespace Tests;

use App\Jobs\InsertWeekendHolidaysJob;
use App\Jobs\RabbitMQJob;
use App\Jobs\YearSetupCheckJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

class YearSetupCheckTest extends TestCase
{
    use TrackingDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useTrackingDatabase();
        Queue::fake();
        $tables = [
            'users' => 'id status deleted_at', 'roles' => 'id code', 'user_roles' => 'user_id role_id valid_to',
            'employee_official_information' => 'employee_user_id emp_code employee_type_id joining_date provisioner_days leave_policy_id gross_salary basic_salary branch_id department_id section_id sub_section_id deleted_at',
            'leave_policies' => 'id deleted_at',
            'leave_policy_details' => 'leave_policy_id leave_head_id days carry_forward carry_forward_limit encashment encashment_basis encashment_basis_rate encashment_method deleted_at',
            'employee_leave_balances' => 'employee_user_id leave_head_id leave_policy_id forwarded achived_this_year current_balance used encashed_balance valid_until fiscal_year updated_user_id updated_at created_user_id created_at deleted_at',
            'employee_weekend_days' => 'employee_user_id php_week_day_code is_alternated alternate_starting_date deleted_by deleted_at',
            'holiday_types' => 'id title status for_year day_month_collection deleted_at',
            'holidays' => 'employee_user_id name day month year date holiday_type_id recurring recurring_rule description status created_user_id updated_user_id created_at deleted_at',
            'working_days' => 'employee_user_id year month total_days holidays_count weekends_count working_days_count created_user_id created_at',
        ];
        foreach ($tables as $name => $columns) {
            Schema::create($name, function ($t) use ($columns) {
                $t->increments('row_id');
                foreach (explode(' ', $columns) as $c) {
                    $t->string($c)->nullable();
                }
            });
        }
        DB::table('leave_policies')->insert(['id' => 1]);
        DB::table('leave_policy_details')->insert([['leave_policy_id' => 1, 'leave_head_id' => 1, 'days' => 7], ['leave_policy_id' => 1, 'leave_head_id' => 6, 'days' => 0]]);
        DB::table('roles')->insert(['id' => 3, 'code' => 'hr_admin']);
        DB::table('user_roles')->insert(['user_id' => 1, 'role_id' => 3]);
        $this->employee(1);
        $this->employee(2);
        // as saved before the year starts: status 0. A deleted list has status 0 too
        DB::table('holiday_types')->insert([
            ['id' => 40, 'title' => 'festival_holiday', 'status' => 0, 'for_year' => 2027, 'day_month_collection' => '[{"date":"2027-03-10","description":"Eid"}]', 'deleted_at' => null],
            ['id' => 41, 'title' => 'public_holiday', 'status' => 0, 'for_year' => 2027, 'day_month_collection' => '[{"date":"2027-05-01","description":"x"}]', 'deleted_at' => '2026-12-01'],
        ]);
    }

    private function employee(int $id, int $type = 69, string $joined = '2020-01-01', bool $weekend = true): void
    {
        DB::table('users')->insert(['id' => $id, 'status' => 1]);
        DB::table('employee_official_information')->insert(['employee_user_id' => $id, 'emp_code' => "E$id", 'employee_type_id' => $type,
            'joining_date' => $joined, 'provisioner_days' => 180, 'leave_policy_id' => 1, 'gross_salary' => 30000, 'basic_salary' => 15000]);
        if ($weekend) {
            DB::table('employee_weekend_days')->insert(['employee_user_id' => $id, 'php_week_day_code' => 5, 'is_alternated' => 0]);
        }
    }

    private function message(string $date): ?string
    {
        Queue::fake();
        (new YearSetupCheckJob(['date' => $date]))->handle();
        $job = Queue::pushed(RabbitMQJob::class)->first();
        return $job ? json_encode((fn () => $this->data)->call($job)) : null;
    }

    public function testHolidayJobReadsListsSavedBeforeTheYearButNotDeletedOnes(): void
    {
        (new InsertWeekendHolidaysJob(['year' => 2027]))->handle();
        $this->assertSame(['2027-03-10'], DB::table('holidays')->where('holiday_type_id', '!=', 8)->distinct()->pluck('date')->all());
        $this->assertSame(2, DB::table('holidays')->where('date', '2027-03-10')->count());
    }

    public function testGivesMissingLeaveOnceAndThenStaysQuiet(): void
    {
        (new InsertWeekendHolidaysJob(['year' => 2027]))->handle();
        $this->assertNull($this->message('2027-01-01'));
        $this->assertSame(4, DB::table('employee_leave_balances')->where('fiscal_year', 2027)->count()); // 2 employees x 2 heads
        $this->assertNull($this->message('2027-01-02'));
        $this->assertSame(4, DB::table('employee_leave_balances')->count());
    }

    public function testNeverGivesLeaveBefore2027(): void
    {
        $this->message('2026-12-31');
        $this->assertSame(0, DB::table('employee_leave_balances')->count());
    }

    public function testReportsWhatNeedsAPerson(): void
    {
        (new InsertWeekendHolidaysJob(['year' => 2027]))->handle();
        $this->employee(3, 69, '2020-01-01', false); // no weekend day, no holidays
        $this->employee(4, 69, '2027-02-01');        // leave start later in the year, nothing created
        DB::table('holidays')->where('employee_user_id', 2)->where('date', '2027-03-10')->update(['deleted_at' => '2027-01-05']); // taken off on purpose
        $text = $this->message('2027-02-02');
        $this->assertStringContainsString('No weekend day set: 1 employee(s) - E3', $text);
        $this->assertStringContainsString('2027 weekends not created: 1 employee(s) - E4', $text);
        $this->assertStringContainsString('2027 public holidays missing: 2 employee(s) - E3, E4', $text);
        $this->assertStringContainsString('No 2027 leave balance: 1 employee(s) - E4', $text); // prorated days: HR
        $this->assertStringContainsString('"user_ids":["1"]', $text);
    }

    public function testReportsAnEmptyHolidayList(): void
    {
        DB::table('holiday_types')->update(['day_month_collection' => null]);
        $this->assertStringContainsString('The 2027 holiday list is empty', $this->message('2027-01-01'));
    }
}
