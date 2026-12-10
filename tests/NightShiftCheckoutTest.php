<?php

namespace Tests;

use App\Services\AttendanceProcessingService;
use App\Services\PreviousDayOutPunchUpdateService;

// Decisions 2026-12-03 (2206005 07-11, 2606003 16-11): night shift same-evening punch is not an out,
// night checkout = punch nearest clock_out, day shift closed early takes no after-midnight overtime.
class NightShiftCheckoutTest extends TestCase
{
    private object $night;
    private object $day;

    protected function setUp(): void
    {
        parent::setUp();
        $this->night = (object) ['start_check_in_time' => '19:00:00', 'end_check_in_time' => '22:05:00', 'clock_in' => '20:00:00',
            'clock_out' => '08:00:00', 'clock_out_start_time' => '05:15:00', 'is_overnight' => 1];
        $this->day = (object) ['start_check_in_time' => '06:00:00', 'end_check_in_time' => '10:31:00', 'clock_in' => '09:00:00',
            'clock_out' => '18:00:00', 'clock_out_start_time' => '16:00:00', 'is_overnight' => 0];
    }

    private function row(array $punches): object
    {
        return (object) ['employee_user_id' => 1, 'employeeAttendanceTemps' => collect(array_map(
            fn ($p) => (object) ['punch_datetime' => $p], $punches
        ))];
    }

    private function invokePrivate(object $service, string $method, array $args): array
    {
        $m = new \ReflectionMethod($service, $method);
        $m->setAccessible(true);
        return $m->invoke($service, ...$args);
    }

    public function testNightShiftSameEveningPunchIsNotTheOut(): void
    {
        $row = $this->row(['2026-11-07 08:06:00', '2026-11-07 13:45:58', '2026-11-07 19:45:32', '2026-11-07 22:14:56']);
        [$first, $last] = $this->invokePrivate(new AttendanceProcessingService(), 'resolveFirstLastPunch', [$row, '2026-11-07', $this->night]);
        $this->assertSame('2026-11-07 19:45:32', $first->punch_datetime);
        $this->assertNull($last);

        // day shift unchanged: in + out the same day
        $row = $this->row(['2026-11-16 08:59:38', '2026-11-16 11:50:33']);
        [$first, $last] = $this->invokePrivate(new AttendanceProcessingService(), 'resolveFirstLastPunch', [$row, '2026-11-16', $this->day]);
        $this->assertSame('2026-11-16 11:50:33', $last->punch_datetime);
    }

    public function testNightCheckoutIsPunchNearestClockOut(): void
    {
        $row = $this->row(['2026-11-07 08:06:00', '2026-11-07 13:45:58', '2026-11-07 19:45:32']);
        [, , $checkout] = $this->invokePrivate(new PreviousDayOutPunchUpdateService(), 'resolveFirstLastPunch',
            [$row, '2026-11-07', $this->night, $this->night, '2026-11-06']);
        $this->assertSame('2026-11-07 08:06:00', $checkout->punch_datetime);

        // single-day overtime still takes the latest after-midnight punch
        $row = $this->row(['2026-11-17 00:07:17', '2026-11-17 01:30:00', '2026-11-17 08:53:41']);
        [, , $checkout] = $this->invokePrivate(new PreviousDayOutPunchUpdateService(), 'resolveFirstLastPunch',
            [$row, '2026-11-17', $this->day, $this->day, '2026-11-16']);
        $this->assertSame('2026-11-17 01:30:00', $checkout->punch_datetime);
    }

    public function testDayClosedBeforeShiftEndTakesNoOvertime(): void
    {
        $att = fn ($outDate, $outTime) => (object) ['out_date' => $outDate, 'out_time' => $outTime];
        $this->assertTrue(PreviousDayOutPunchUpdateService::closedBeforeShiftEnd($att('2026-11-16', '11:50:33'), '2026-11-16', $this->day));
        $this->assertFalse(PreviousDayOutPunchUpdateService::closedBeforeShiftEnd($att('2026-11-16', '18:20:00'), '2026-11-16', $this->day));
        $this->assertFalse(PreviousDayOutPunchUpdateService::closedBeforeShiftEnd($att(null, null), '2026-11-16', $this->day));
        $this->assertFalse(PreviousDayOutPunchUpdateService::closedBeforeShiftEnd($att('2026-11-17', '00:07:17'), '2026-11-16', $this->day));
    }
}
