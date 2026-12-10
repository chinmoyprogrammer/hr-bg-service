<?php

namespace Tests;

use App\Models\EmployeeOfficialInformation as Official;
use Illuminate\Support\Facades\DB;

/** Who the attendance jobs load: active users, and inactive ones until users.resign_date (in-memory sqlite). */
class ResignDateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->configure('database');
        config(['database.connections.mysql' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'mysql']);
        DB::purge('mysql');
        DB::statement('create table users (id integer, status integer, resign_date date)');
        DB::statement('create table employee_official_information (employee_user_id integer, deleted_at datetime)');
        // 1 active, 2 rejoined (active, old resign date), 3 resigned 10 Nov, 4 inactive without a resign date
        foreach ([[1, 1, null], [2, 1, '2025-01-31'], [3, 0, '2026-11-10'], [4, 0, null]] as [$id, $status, $resignDate]) {
            DB::table('users')->insert(['id' => $id, 'status' => $status, 'resign_date' => $resignDate]);
            DB::table('employee_official_information')->insert(['employee_user_id' => $id]);
        }
    }

    public function testEmployedFrom(): void
    {
        $ids = fn (string $from) => Official::employedFrom($from)->pluck('employee_user_id')->sort()->values()->all();

        $this->assertEquals([1, 2, 3], $ids('2026-11-09'));
        $this->assertEquals([1, 2, 3], $ids('2026-11-10')); // the resign date is still a working day
        $this->assertEquals([1, 2], $ids('2026-11-11'));
    }

    public function testLastWorkingDaysHoldsInactiveUsersOnly(): void
    {
        $this->assertEquals([3 => '2026-11-10', 4 => null], Official::lastWorkingDays([1, 2, 3, 4]));
    }
}
