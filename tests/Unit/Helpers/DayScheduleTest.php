<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once JEM_TEST_ROOT . '/site/classes/dayschedule.class.php';

final class DayScheduleTest extends TestCase
{
    private function event(?string $mode = null): object
    {
        return (object) ['id' => 1, 'dates' => '2026-11-05', 'enddates' => '2026-11-07',
            'times' => '10:00:00', 'endtimes' => '18:00:00',
            'attribs' => $mode ? ['event_schedule' => ['version' => 1, 'mode' => $mode, 'days' => []]] : []];
    }

    #[DataProvider('dailyModes')]
    public function testDailyHoursAndLegacyStayDailyWithoutMutatingDates(?string $mode): void
    {
        $event = $this->event($mode);
        foreach (['2026-11-05', '2026-11-06', '2026-11-07'] as $day) {
            $row = JemDaySchedule::project($event, $day, 'Europe/Madrid')[0];
            self::assertSame('10:00 - 18:00', $row->day_schedule['label']);
            self::assertSame('2026-11-05', $row->dates);
            self::assertSame('2026-11-07', $row->enddates);
        }
        self::assertSame([], JemDaySchedule::project($event, '2026-11-08'));
        self::assertFalse(isset($event->day_schedule));
    }

    public static function dailyModes(): array
    {
        return [[null], ['daily']];
    }

    public function testContinuousClipsEachDayAndKeepsActualRange(): void
    {
        $event = $this->event('continuous');
        foreach (['2026-11-05' => '10:00 - 24:00', '2026-11-06' => '00:00 - 24:00',
            '2026-11-07' => '00:00 - 18:00'] as $day => $label) {
            $part = JemDaySchedule::project($event, $day, 'Europe/Madrid')[0]->day_schedule;
            self::assertSame($label, $part['label']);
            self::assertTrue($part['continuation']);
            self::assertSame('2026-11-05 10:00 - 2026-11-07 18:00 Europe/Madrid', $part['actual']);
        }
    }

    #[DataProvider('overnightModes')]
    public function testLegacyAndExplicitOvernightUseActualEnd(?string $mode): void
    {
        $event = $this->event($mode);
        $event->enddates = '2026-11-06';
        $event->times = '23:30:00';
        $event->endtimes = '01:30:00';
        self::assertSame('23:30 - 24:00', JemDaySchedule::project($event, '2026-11-05')[0]->day_schedule['label']);
        self::assertSame('00:00 - 01:30', JemDaySchedule::project($event, '2026-11-06')[0]->day_schedule['label']);
        $event->endtimes = '00:00:00';
        self::assertSame([], JemDaySchedule::project($event, '2026-11-06'));
    }

    public static function overnightModes(): array
    {
        return [[null], ['continuous']];
    }

    public function testProgrammeSessionsClosedAndAllDay(): void
    {
        $event = $this->event('per_day');
        $event->attribs['event_schedule']['days'] = [
            ['offset' => 0, 'closed' => false, 'all_day' => false, 'slots' => [
                ['start' => '09:00', 'end' => '12:00'], ['start' => '14:00', 'end' => '17:00']]],
            ['offset' => 1, 'closed' => true, 'all_day' => false, 'slots' => []],
            ['offset' => 2, 'closed' => false, 'all_day' => true, 'slots' => []],
        ];
        $sessions = JemDaySchedule::project($event, '2026-11-05');
        self::assertCount(2, $sessions);
        self::assertSame(['09:00 - 12:00', '14:00 - 17:00'], array_column(array_column($sessions, 'day_schedule'), 'label'));
        self::assertSame([], JemDaySchedule::project($event, '2026-11-06'));
        self::assertTrue(JemDaySchedule::project($event, '2026-11-07')[0]->day_schedule['all_day']);
    }

    public function testUnknownEndAndPointHaveVisualSpaceWithoutInventedLabels(): void
    {
        $event = $this->event('daily');
        $event->times = '23:45:00';
        $event->endtimes = null;
        $part = JemDaySchedule::project($event, '2026-11-05')[0]->day_schedule;
        self::assertSame('23:45', $part['label']);
        self::assertSame('', $part['end_label']);
        self::assertSame(strtotime('2026-11-06 UTC'), $part['end']);
        $event->endtimes = '23:45:00';
        $point = JemDaySchedule::project($event, '2026-11-05')[0]->day_schedule;
        self::assertSame('23:45', $point['label']);
        self::assertGreaterThan($point['start'], $point['end']);
    }

    public function testClockCoordinatesAreIndependentOfPhpTimezoneAcrossDst(): void
    {
        $original = date_default_timezone_get();
        try {
            date_default_timezone_set('Pacific/Auckland');
            $event = $this->event('continuous');
            $event->dates = '2026-10-24';
            $event->enddates = '2026-10-26';
            $part = JemDaySchedule::project($event, '2026-10-25', 'Europe/Madrid')[0]->day_schedule;
            self::assertSame('00:00 - 24:00', $part['label']);
            self::assertSame(86400, $part['end'] - $part['start']);
            self::assertSame('00:00', gmdate('H:i', $part['start']));
        } finally {
            date_default_timezone_set($original);
        }
    }

    public function testSpringGapInsideLegacyOvernightSpanStaysContinuous(): void
    {
        $event = $this->event();
        $event->dates = '2027-03-26';
        $event->enddates = '2027-03-29';
        $event->times = '20:00:00';
        $event->endtimes = '02:00:00';
        foreach ([26 => '20:00 - 24:00', 27 => '00:00 - 24:00', 28 => '00:00 - 24:00', 29 => '00:00 - 02:00'] as $day => $label) {
            $projected = JemDaySchedule::project($event, '2027-03-' . $day, 'Europe/Amsterdam');
            self::assertSame($label, $projected[0]->day_schedule['label']);
        }
    }

    #[DataProvider('springGapCases')]
    public function testSpringGapInStoredHoursIsProjectedWithoutChangingTheSource(
        ?string $mode,
        string $zone,
        string $day,
        string $time,
        string $expected
    ): void {
        $event = $this->event($mode);
        $event->enddates = $day;
        $event->dates = $mode === 'daily' ? $day : (new DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d');
        $event->times = $mode === 'daily' ? '01:00:00' : '20:00:00';
        $event->endtimes = $time;
        $rows = JemDaySchedule::project($event, $day, $zone);
        self::assertCount(1, $rows);
        self::assertSame($expected, $rows[0]->day_schedule['end_label']);
        self::assertSame($time, $event->endtimes);
    }

    public static function springGapCases(): iterable
    {
        yield 'legacy' => [null, 'Europe/Amsterdam', '2027-03-28', '02:00:00', '03:00'];
        yield 'continuous' => ['continuous', 'Europe/Amsterdam', '2027-03-28', '02:30:00', '03:30'];
        yield 'daily' => ['daily', 'Europe/Amsterdam', '2027-03-28', '02:15:00', '03:15'];
        yield 'half hour' => ['daily', 'Australia/Lord_Howe', '2026-10-04', '02:10:00', '02:40'];
        yield 'no gap' => [null, 'UTC', '2027-03-28', '02:00:00', '02:00'];
        yield 'autumn' => [null, 'Europe/Amsterdam', '2027-10-31', '02:00:00', '02:00'];
    }

    public function testSpringGapInPerDaySlotsUsesSameTimeInDayAndCalendar(): void
    {
        require_once JEM_TEST_ROOT . '/site/classes/calendarschedule.class.php';
        $event = $this->event('per_day');
        $event->dates = $event->enddates = '2027-03-28';
        $event->attribs['event_schedule']['days'][] = [
            'offset' => 0, 'closed' => false, 'all_day' => false,
            'slots' => [['start' => '01:00', 'end' => '02:30'], ['start' => '12:00', 'end' => '14:00']],
        ];
        $rows = JemDaySchedule::project($event, $event->dates, 'Europe/Amsterdam');
        self::assertSame('01:00 - 03:30', $rows[0]->day_schedule['label']);
        self::assertSame('12:00 - 14:00', $rows[1]->day_schedule['label']);
        $calendar = JemCalendarSchedule::projectPerDay($event, 'Europe/Amsterdam');
        self::assertSame(['03:30:00', '14:00:00'], array_column($calendar, 'endtimes'));

        $this->expectExceptionMessage('COM_JEM_SCHEDULE_INVALID_LOCAL_TIME');
        JemEventSchedule::intervals($event, 'Europe/Amsterdam');
    }

    public function testSpringGapDoesNotTurnAPointIntoALongerEvent(): void
    {
        $event = $this->event('daily');
        $event->dates = $event->enddates = '2027-03-28';
        $event->times = $event->endtimes = '02:30:00';
        $rows = JemDaySchedule::project($event, $event->dates, 'Europe/Amsterdam');
        self::assertSame('03:30', $rows[0]->day_schedule['label']);
    }

    public function testLanesUseFinalRenderedExtentsAndReuseFreeLanes(): void
    {
        $items = [];
        foreach ([[0, 10], [0, 30], [8, 5], [13, 3], [30, 8]] as $id => $position) {
            $row = (object) ['id' => $id, 'day_schedule' => ['key' => '0-0']];
            $items[] = [$row, 0, 0, 'position' => $position];
        }
        $result = JemDaySchedule::lanes($items);
        self::assertSame(3, $result['count']);
        foreach ($result['items'] as $a => $left) {
            foreach (array_slice($result['items'], $a + 1) as $right) {
                if ($left['position'][2] === $right['position'][2]) {
                    self::assertLessThanOrEqual($right['position'][0], $left['position'][0] + $left['position'][1]);
                }
            }
        }
        self::assertSame($result, JemDaySchedule::lanes(array_reverse($items)));
    }
}
