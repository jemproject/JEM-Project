<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SeriesPeriodTest extends TestCase
{
    protected function setUp(): void
    {
        require_once JEM_TEST_ROOT . '/tests/Support/cancellation_lookup_environment.php';
        require_once JEM_TEST_ROOT . '/site/classes/eventseries.class.php';
    }

    public function testDefaultsAndPartialSaves(): void
    {
        $base = ['recurrence_type' => 2, 'registra' => 2, 'attribs' => ['note' => 19]];
        $data = $base;
        JemSeriesPeriod::prepare($data, [], false, false);
        self::assertSame('relative', JemSeriesPeriod::mode($data));
        self::assertSame(19, $data['attribs']['note']);
        $data = $base + ['seriesbooking' => 1];
        JemSeriesPeriod::prepare($data, [], false, false);
        self::assertSame('shared', JemSeriesPeriod::mode($data));

        $data = $base;
        JemSeriesPeriod::prepare($data, $base, false, false);
        self::assertSame('shared', JemSeriesPeriod::mode($data));
        $data = ['recurrence_type' => 0, 'series_period' => 'relative'];
        JemSeriesPeriod::prepare($data, [], true, false);
        self::assertSame('relative', JemSeriesPeriod::mode($data));
        $child = ['series_period' => 'shared'];
        JemSeriesPeriod::prepare($child, $data, true, true);
        self::assertSame('relative', JemSeriesPeriod::mode($child));
        $partial = ['recurrence_type' => 0];
        JemSeriesPeriod::prepare($partial, $data + ['series_id' => 5], true, false);
        self::assertSame('relative', JemSeriesPeriod::mode($partial));
        $this->expectException(InvalidArgumentException::class);
        $mixed = $base + ['seriesbooking' => 1, 'singlebooking' => 1];
        JemSeriesPeriod::prepare($mixed, [], false, false);
    }

    public function testLocalTimeAcrossBothClockChangesAndSkippedDates(): void
    {
        $root = ['dates' => '2027-03-22', 'timezone' => 'Europe/Madrid', 'attribs' => '{"series_period":"relative"}',
            'registra_from' => '2027-03-08 07:00:00', 'registra_until' => '2027-03-21 17:00:00',
            'unregistra_until' => '2027-03-21 19:00:00'];
        $april = JemSeriesPeriod::periods($root, '2027-04-12');
        self::assertSame('2027-03-29 06:00:00', $april['registra_from']);
        self::assertSame('2027-04-11 16:00:00', $april['registra_until']);
        self::assertSame('2027-04-11 18:00:00', $april['unregistra_until']);
        $november = JemSeriesPeriod::periods($root, '2027-11-08');
        self::assertSame('2027-10-25 06:00:00', $november['registra_from']);
        self::assertSame('2027-11-07 17:00:00', $november['registra_until']);
        $root['unregistra_until'] = null;
        self::assertNull(JemSeriesPeriod::periods($root, '2027-11-08')['unregistra_until']);
    }

    public function testCustomScheduleMovesOnlyInheritedDates(): void
    {
        $root = ['dates' => '2027-02-01', 'attribs' => ['series_period' => 'relative'],
            'registra_from' => '2027-01-18 08:00:00', 'registra_until' => '2027-01-31 18:00:00'];
        $child = $root;
        JemEventSeriesSchedule::apply($child, ['date' => '2027-03-01', 'time' => '19:00', 'end_date' => '', 'end_time' => '']);
        JemSeriesPeriod::inherit($child, $root);
        self::assertSame('2027-02-15 08:00:00', $child['registra_from']);
        self::assertSame('2027-02-28 18:00:00', $child['registra_until']);
        $child['registra_until'] = '2027-02-26 12:00:00';
        $moved = array_replace($child, ['dates' => '2027-03-08']);
        JemSeriesPeriod::inherit($moved, $root, $root, $child);
        self::assertSame('2027-02-22 08:00:00', $moved['registra_from']);
        self::assertSame('2027-02-26 12:00:00', $moved['registra_until']);
        $shared = array_replace($root, ['attribs' => ['series_period' => 'shared']]);
        JemSeriesPeriod::inherit($moved, $shared, $root, $child);
        self::assertSame($root['registra_until'], $moved['registra_until']);
        self::assertSame('shared', JemSeriesPeriod::mode($moved));
    }

    /** Exercise the real preview and registration controller model with a fixed clock. */
    public function testMixedBookingFromLaterOccurrence(): void
    {
        $db = new class extends CancellationDatabase {
            public function loadObject()
            {
                if (is_string($this->query) && str_contains($this->query, 'AND recurrence_first_id = 0')) {
                    return clone $this->events[10];
                }
                return parent::loadObject();
            }
        };
        Factory::$database = $db;
        $input = new CancellationValues(['reg_check' => 1, 'addplaces' => 1, 'reg_check_series' => '1']);
        Factory::$application = new CancellationApplication($input);
        JemFactory::$user = new CancellationValues(['id' => 42, 'guest' => 0, 'block' => 0]);
        $root = [
            'id' => 10, 'did' => 10, 'title' => 'Session', 'dates' => '2026-12-28',
            'published' => 1, 'access' => 1, 'event_status' => 'scheduled', 'registra' => 2, 'unregistra' => 1,
            'params' => new CancellationValues(['access-view' => true]), 'recurrence_type' => 2,
            'recurrence_first_id' => 0, 'series_id' => 0, 'seriesbooking' => 1, 'singlebooking' => 1,
            'maxplaces' => 20, 'waitinglist' => 1, 'minbookeduser' => 1, 'maxbookeduser' => 5,
            'registra_from' => '2026-12-14 08:00:00', 'registra_until' => '2026-12-27 18:00:00',
            'attribs' => ['series_period' => 'relative'], 'testNow' => strtotime('2026-12-20 12:00 UTC'),
        ];
        foreach (range(10, 15) as $id) {
            $day = gmdate('Y-m-d', strtotime('2026-12-28 UTC +' . ($id - 10) . ' weeks'));
            $db->events[$id] = (object) array_replace($root, JemSeriesPeriod::periods($root, $day), [
                'dates' => $day, 'id' => $id, 'did' => $id, 'recurrence_first_id' => $id === 10 ? 0 : 10,
            ]);
        }
        $model = new CancellationEventModel();
        $model->series = array_values($db->events);
        $model->setId(11);
        $preview = $model->getSeriesBookingPreview($db->events[11], []);
        self::assertCount(6, $preview['dates']);
        $input->values['series_revision'] = $preview['revision'];
        $input->values['reg_check_series'] = '0';
        self::assertFalse($model->userregister());
        self::assertSame([], JemRegistrationService::$writes);
        $input->values['reg_check_series'] = '1';
        self::assertGreaterThan(0, $model->userregister(), $model->getError());
        self::assertCount(6, JemRegistrationService::$writes[0]);
        JemRegistrationService::$writes = [];
        foreach ($db->events as $event) {
            $event->testNow = strtotime('2026-12-27 18:00 UTC');
        }
        self::assertSame([], $model->getSeriesBookingPreview($db->events[11], [])['dates']);
        self::assertFalse($model->userregister());
        self::assertSame([], JemRegistrationService::$writes);
        $input->values['reg_check_series'] = '0';
        self::assertGreaterThan(0, $model->userregister(), $model->getError());
        self::assertSame([11], array_column(JemRegistrationService::$writes[0], 'event'));
    }
}
