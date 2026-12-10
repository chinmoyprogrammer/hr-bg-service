<?php

use App\Models\EmployeeOfficialInformation as Official;
use PHPUnit\Framework\TestCase as PlainTestCase;

/** The separation effective date is the last working day: attendance up to and including it, none after. */
class EmployedOnTest extends PlainTestCase
{
    public function testLastWorkingDayRule(): void
    {
        $lastDays = [7 => '2026-11-30', 8 => null]; // 7 separated, 8 inactive without separation; others active

        $this->assertTrue(Official::employedOn(1, '2026-12-05', $lastDays));   // active
        $this->assertTrue(Official::employedOn(7, '2026-11-29', $lastDays));   // before last day
        $this->assertTrue(Official::employedOn(7, '2026-11-30', $lastDays));   // last working day itself
        $this->assertFalse(Official::employedOn(7, '2026-12-01', $lastDays));  // after it
        $this->assertFalse(Official::employedOn(8, '2026-11-01', $lastDays));  // no separation: never
    }

    /** org on a date = latest history row on/before it; same-day rows keep the later one */
    public function testOrgOnDate(): void
    {
        $a = ['branch_id' => 4, 'department_id' => 13, 'section_id' => 22, 'sub_section_id' => null];
        $b = ['branch_id' => 9, 'department_id' => 13, 'section_id' => 22, 'sub_section_id' => null];
        $c = ['branch_id' => 5, 'department_id' => 5, 'section_id' => null, 'sub_section_id' => null];
        $histories = [7 => [['2024-02-20', $a], ['2026-11-10', $b], ['2026-11-10', $c]]];

        $this->assertNull(Official::orgOn($histories, 7, '2024-02-19'));   // before any row: caller uses current org
        $this->assertSame($a, Official::orgOn($histories, 7, '2026-11-09'));
        $this->assertSame($c, Official::orgOn($histories, 7, '2026-11-10')); // two changes that day: the later
        $this->assertSame($c, Official::orgOn($histories, 7, '2026-12-01'));
        $this->assertNull(Official::orgOn($histories, 8, '2026-11-10'));   // no history at all
    }
}
