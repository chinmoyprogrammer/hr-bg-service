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

    public function testRefusalKeepsOneOpenAndDoesNotStopTheRest(): void
    {
        $this->app->configure('database');
        config(['database.connections.mysql' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'mysql']);
        DB::purge('mysql');
        DB::statement('create table users (id integer, username text, status integer, login_eligibility integer, resign_date date, created_at datetime, updated_at datetime, deleted_at datetime)');
        DB::statement('create table employee_official_information (employee_user_id integer, emp_code_old integer, deleted_at datetime)');
        DB::statement('create table business_settings (settings_key text, setting_name text, value text, deleted_at datetime)');
        DB::table('business_settings')->insert(['settings_key' => 'SYNC_STATUS', 'setting_name' => 'apiResign', 'value' => '0']);
        DB::statement('create table separation_applications (id integer, employee_user_id integer, separation_type_id integer, status text, effective_date date, reason text, employee_status_updated integer, created_at datetime, updated_at datetime, deleted_at datetime)');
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
}
