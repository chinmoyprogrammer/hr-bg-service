<?php

namespace Tests;

use App\Jobs\EmployeeDeactivation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** ZKBio gets its own employee id, never our code; failures stay open for the next run (fake ZKBio, in-memory sqlite). */
class EmployeeDeactivationTest extends TestCase
{
    /** ZKBio employees: emp_code => id. 77 is the id of somebody whose code is 9001. */
    private array $device = ['2611022' => 1278, '2356' => 576, '0105' => 11, '9001' => 77, '2607030' => 1142, '2607020' => 1130];
    private array $resigned = ['1090'];
    private array $refuse = [];
    private array $posted = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['RESIGN_API_URL' => 'http://zk.test/personnel/api/resigns/', 'DEVICE_EMPLOYEE_API_URL' => '', 'JWT_API_URL' => 'http://zk.test/token/'] as $k => $v) {
            $_ENV[$k] = $_SERVER[$k] = $v;
        }
        Queue::fake();
        Http::fake(function ($request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $code = $query['emp_code'] ?? '';
            if (str_contains($request->url(), '/token/')) {
                return Http::response(['token' => 't']);
            }
            if ($request->method() === 'POST') {
                $this->posted[] = $request['employee'];
                return in_array($request['employee'], $this->refuse) ? Http::response(['employee' => ['no']], 400) : Http::response(['id' => 1], 201);
            }
            if (str_contains($request->url(), '/employees/')) {
                return Http::response(['data' => isset($this->device[$code]) ? [['id' => $this->device[$code], 'emp_code' => $code]] : []]);
            }
            return Http::response(['data' => in_array($code, $this->resigned) ? [['id' => 5, 'employee' => ['emp_code' => $code]]] : []]);
        });
    }

    public function testDeviceIdIsLookedUpByCode(): void
    {
        $this->assertTrue(deactivateEmployeeFromDevice('2611022', 2611022));  // new code
        $this->assertTrue(deactivateEmployeeFromDevice('2410003', 2356));     // old code
        $this->assertTrue(deactivateEmployeeFromDevice('1108001', 105));      // old code, zero-padded there
        $this->assertSame([1278, 576, 11], $this->posted);

        $this->assertTrue(deactivateEmployeeFromDevice('1804004', 77));       // 77 is another person's id
        $this->assertTrue(deactivateEmployeeFromDevice('1901001', 1090));     // already resigned
        $this->assertCount(3, $this->posted);

        $this->refuse = [1278];
        $this->assertFalse(deactivateEmployeeFromDevice('2611022'));
        $this->assertCount(4, $this->posted); // a refusal is not repeated
    }

    /** 2607020 is one person's new code and another's old code; the old code decides. */
    public function testOldCodeWinsOverAnotherPersonsNewCode(): void
    {
        $this->assertTrue(deactivateEmployeeFromDevice('2607020', 2607030));
        $this->assertTrue(deactivateEmployeeFromDevice('2608006', 2607020));
        $this->assertSame([1142, 1130], $this->posted);

        // once resigned there, a repeat must not fall through to the other person
        unset($this->device['2607030']);
        $this->resigned[] = '2607030';
        $this->assertTrue(deactivateEmployeeFromDevice('2607020', 2607030));
        $this->assertCount(2, $this->posted);
    }

    private function tables(): void
    {
        $this->app->configure('database');
        config(['database.connections.mysql' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'mysql']);
        DB::purge('mysql');
        DB::statement('create table users (id integer, username text, status integer, login_eligibility integer, resign_date date, created_at datetime, updated_at datetime, deleted_at datetime)');
        DB::statement('create table employee_official_information (employee_user_id integer, emp_code_old integer, actual_shift_id integer, deleted_at datetime)');
        DB::statement('create table business_settings (settings_key text, setting_name text, value text, deleted_at datetime)');
        DB::table('business_settings')->insert(['settings_key' => 'SYNC_STATUS', 'setting_name' => 'apiResign', 'value' => '0']);
        DB::statement('create table separation_applications (id integer, employee_user_id integer, separation_type_id integer, action_type text, old_erp_resign_synced integer, old_erp_resign_id integer, status text, effective_date date, reason text, employee_status_updated integer, created_at datetime, updated_at datetime, deleted_at datetime)');
        DB::statement('create table shifts (id integer, is_overnight integer)');
        DB::table('shifts')->insert([['id' => 1, 'is_overnight' => 0], ['id' => 3, 'is_overnight' => 1]]);
        DB::statement('create table rosters (id integer, deleted_by integer, deleted_at datetime)');
        DB::table('rosters')->insert(['id' => 1]);
        DB::statement('create table roster_assignments (roster_id integer, employee_user_id integer, shift_id integer, from_date date, deleted_at datetime)');
    }

    public function testRefusalKeepsOneOpenAndDoesNotStopTheRest(): void
    {
        $this->tables();
        // 1 refused by ZKBio, 2 fine, 3 deactivated earlier and active again (rejoined)
        foreach ([[1, '2611022', null], [2, '2356', null], [3, '9001', '2026-12-20']] as [$id, $code, $resignDate]) {
            DB::table('users')->insert(['id' => $id, 'username' => $code, 'status' => 1, 'login_eligibility' => 1, 'resign_date' => $resignDate]);
            DB::table('separation_applications')->insert(['id' => $id, 'employee_user_id' => $id, 'separation_type_id' => 2, 'status' => 'Approved', 'effective_date' => '2026-12-20', 'reason' => 'x', 'employee_status_updated' => 0]);
        }
        $this->refuse = [1278];

        (new EmployeeDeactivation(['date' => '2026-12-22']))->handle();

        $this->assertSame([1278, 576], $this->posted);
        $this->assertEquals([1 => 0, 2 => 1, 3 => 1], DB::table('separation_applications')->pluck('employee_status_updated', 'id')->all());
        $this->assertEquals([1 => 0, 2 => 0, 3 => 1], DB::table('users')->pluck('status', 'id')->all());
    }

    /** "After checkout" works the effective date (24 Dec), a night shift until the next morning; "default" does not wait. */
    public function testAfterCheckoutWaitsUntilTheLastDayIsOver(): void
    {
        $this->tables();
        // 1 day shift, 2 night shift, 3 day shift but on a night roster that day, 4 night shift but on a day roster, 5 default
        foreach ([[1, 1, null, 'after_checkout'], [2, 3, null, 'after_checkout'], [3, 1, 3, 'after_checkout'], [4, 3, 1, 'after_checkout'], [5, 1, null, 'default']] as [$id, $shift, $roster, $type]) {
            DB::table('users')->insert(['id' => $id, 'username' => "80$id", 'status' => 1, 'login_eligibility' => 1]);
            DB::table('employee_official_information')->insert(['employee_user_id' => $id, 'actual_shift_id' => $shift]);
            DB::table('separation_applications')->insert(['id' => $id, 'employee_user_id' => $id, 'separation_type_id' => 2, 'action_type' => $type, 'status' => 'Approved', 'effective_date' => '2026-12-24', 'reason' => 'x', 'employee_status_updated' => 0]);
            if ($roster) {
                DB::table('roster_assignments')->insert(['roster_id' => 1, 'employee_user_id' => $id, 'shift_id' => $roster, 'from_date' => '2026-12-24']);
            }
        }
        $activeAfter = function (string $date) {
            (new EmployeeDeactivation(['date' => $date]))->handle();
            return DB::table('users')->where('status', 1)->orderBy('id')->pluck('id')->all();
        };

        $this->assertEquals([1, 2, 3, 4, 5], $activeAfter('2026-12-23'));
        $this->assertEquals([1, 2, 3, 4], $activeAfter('2026-12-24'));
        $this->assertEquals([2, 3], $activeAfter('2026-12-25'));
        $this->assertEquals([], $activeAfter('2026-12-26'));
        $this->assertEquals(['2026-12-24'], DB::table('users')->distinct()->pluck('resign_date')->all());
    }
}
