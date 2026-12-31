<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Language;
use Joomla\CMS\Table\Table;
use Joomla\CMS\User\User;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once dirname(__DIR__) . '/JoomlaTestCase.php';

/** Generate real occurrences using only temporary event, relation and calendar tables. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SpecialDayRecurrenceJoomlaTest extends JoomlaTestCase
{
    private object $db;
    private string $year;

    protected function setUp(): void
    {
        if (defined('JPATH_SITE') && !defined('JPATH_ADMINISTRATOR')) {
            define('JPATH_ADMINISTRATOR', JPATH_SITE . '/administrator');
        }
        self::bootJoomlaSite();
        $app = Factory::getApplication();
        $app->setSession(Factory::getContainer()->get('session.cli'));
        $app->loadIdentity(new User(0));
        $app->getSession()->set('user', $app->getIdentity());
        $app->loadLanguage(new Language('en-GB'));
        Factory::$language = $app->getLanguage();
        $app->input->set('option', 'com_jem');
        defined('JPATH_COMPONENT_ADMINISTRATOR') || define('JPATH_COMPONENT_ADMINISTRATOR', JEM_TEST_ROOT . '/admin');
        require_once JEM_TEST_ROOT . '/site/helpers/helper.php';
        Table::addIncludePath(JEM_TEST_ROOT . '/admin/tables');
        $settings = JemHelper::config();
        $settings->runningupdate = 0;
        $settings->recurrence_anticipation_week = 24;
        $settings->recurrence_anticipation_day = 24;
        JemHelper::globalattribs()->set('calendar_special_days_enabled', 1);
        $this->db = Factory::getContainer()->get('DatabaseDriver');
        $this->db->transactionStart();
        foreach (['special_days', 'types', 'events', 'cats_event_relations', 'links', 'register'] as $table) {
            $definition = $this->db->setQuery("SHOW CREATE TABLE #__jem_$table")->loadRow()[1];
            $this->db->setQuery(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $definition))->execute();
        }
        // Keep the reported dates in the future as the test suite ages.
        $this->year = (string) ((int) date('Y') + (date('m-d') >= '03-10' ? 1 : 0));
        $this->db->setQuery("INSERT INTO #__jem_types (id, name, entity, published, access, attribs)
            VALUES (101, 'Closed', 4, 1, 1, '{\"block_events\":1}')")->execute();
        $this->db->setQuery("INSERT INTO #__jem_special_days
            (id, title, day_type_id, day_type, published, access, start_date, end_date)
            VALUES (1, 'Closed', 101, 'Closed', 1, 99999, '$this->year-03-17', '$this->year-03-17')")->execute();
        $this->db->setQuery("INSERT INTO #__jem_events
            (id, title, alias, dates, recurrence_type, recurrence_number, recurrence_limit_date, published, attribs, introtext, `fulltext`, created_by_alias, metadata)
            VALUES (10, 'Course', 'course', '$this->year-03-10', 2, 1, '$this->year-04-07', 1, '{}', '', '', '', '{}')")->execute();
        $this->db->setQuery('INSERT INTO #__jem_cats_event_relations (itemid, catid) VALUES (10, 1)')->execute();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->transactionRollback();
        }
    }

    public function testExplicitDatesRejectNewConflictsWithoutRecheckingUnchangedSessions(): void
    {
        require_once JEM_TEST_ROOT . '/site/classes/specialdaypublication.class.php';
        $app = Factory::getApplication();
        $app->getLanguage()->load('com_jem', JEM_TEST_ROOT . '/admin', 'en-GB', true, false);
        $publication = new JemSpecialDayPublication();
        $blocked = $this->year . '-03-17';
        $open = ['dates' => $this->year . '-03-10', 'enddates' => null];
        $closed = ['dates' => $blocked, 'enddates' => null];
        $span = ['dates' => $this->year . '-03-16', 'enddates' => $this->year . '-03-18'];
        foreach ([$closed, $span] as $date) {
            $error = $publication->customSeriesError([1 => $open, 2 => $date]);
            self::assertStringContainsString($blocked, $error);
            self::assertStringNotContainsString('Closed', $error);
            self::assertSame($error, $publication->customSeriesError([2 => $date], [2 => $open]));
            self::assertSame('', $publication->customSeriesError([2 => $date], [2 => $date]));
            self::assertSame('', $publication->customSeriesError([2 => ['published' => 0] + $date]));
        }
        self::assertSame('', $publication->customSeriesError([2 => $open]));
    }

    private function generate(): array
    {
        JemHelper::cleanup(2, 10);
        return $this->db->setQuery("SELECT DATE_FORMAT(dates, '%m-%d') FROM #__jem_events ORDER BY dates")->loadColumn();
    }

    /** Exercise the real table operations used when emptying the event trash. */
    private function trashOccurrence(string $date): object
    {
        $id = (int) $this->db->setQuery("SELECT id FROM #__jem_events WHERE dates='$this->year-$date'")->loadResult();
        $table = Table::getInstance('Event', 'JemTable');
        self::assertTrue($table->load($id));
        self::assertTrue($table->publish([$id], -2));

        return $table;
    }

    private function rootAttributes(): array
    {
        $attributes = $this->db->setQuery('SELECT attribs FROM #__jem_events WHERE id=10')->loadResult();

        return json_decode($attributes, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testPermanentlyDeletedTailStaysAbsentAcrossGenerationRuns(): void
    {
        $this->db->setQuery("UPDATE #__jem_events SET attribs='{\"custom\":\"retained\"}' WHERE id=10")->execute();
        $all = ['03-10', '03-24', '03-31', '04-07'];
        self::assertSame($all, $this->generate());
        $last = $this->trashOccurrence('04-07');
        self::assertSame($all, $this->generate());
        self::assertArrayNotHasKey('series_detached_dates', $this->rootAttributes());
        self::assertTrue($last->delete(), (string) $last->getError());
        $this->db->setQuery("UPDATE #__jem_events SET title='Renamed' WHERE id=10")->execute();
        self::assertSame(['03-10', '03-24', '03-31'], $this->generate());
        $previous = $this->trashOccurrence('03-31');
        self::assertTrue($previous->delete($previous->id), (string) $previous->getError());
        self::assertSame(['03-10', '03-24'], $this->generate());
        self::assertSame(['03-10', '03-24'], $this->generate());
        self::assertSame('retained', $this->rootAttributes()['custom']);
        self::assertEqualsCanonicalizing([$this->year . '-03-31', $this->year . '-04-07'],
            $this->rootAttributes()['series_detached_dates']);
    }

    public function testRemovedOccurrenceDoesNotBlockLaterEligibleDates(): void
    {
        self::assertCount(4, $this->generate());
        $last = $this->trashOccurrence('04-07');
        self::assertTrue($last->delete(), (string) $last->getError());
        // Simulate a wider generation window without replacing the rule in the editor.
        $this->db->setQuery("UPDATE #__jem_events SET recurrence_limit_date='$this->year-04-21'")->execute();
        $expected = ['03-10', '03-24', '03-31', '04-14', '04-21'];
        self::assertSame($expected, $this->generate());
        self::assertSame($expected, $this->generate());
        $child = $this->db->setQuery('SELECT attribs FROM #__jem_events ORDER BY dates DESC LIMIT 1')->loadResult();
        self::assertArrayNotHasKey('series_detached_dates', json_decode($child, true, 512, JSON_THROW_ON_ERROR));
    }

    public function testRestoreAndRollbackLeaveNoDateException(): void
    {
        $all = $this->generate();
        $last = $this->trashOccurrence('04-07');
        self::assertTrue($last->publish([$last->id], 1));
        self::assertSame($all, $this->generate());
        self::assertArrayNotHasKey('series_detached_dates', $this->rootAttributes());

        $this->db->transactionStart(true);
        $last = $this->trashOccurrence('04-07');
        self::assertTrue($last->delete(), (string) $last->getError());
        self::assertSame([$this->year . '-04-07'], $this->rootAttributes()['series_detached_dates']);
        $this->db->transactionRollback(true);
        self::assertArrayNotHasKey('series_detached_dates', $this->rootAttributes());
        self::assertSame($all, $this->generate());
    }

    public function testRebuildingEvenATrashedOccurrenceDoesNotExcludeIt(): void
    {
        require_once JEM_TEST_ROOT . '/admin/models/event.php';
        $all = $this->generate();
        $last = $this->trashOccurrence('04-07');
        $model = new class (['ignore_request' => true]) extends JemModelEvent {
            public function replacementTable(): object
            {
                $this->replacingRecurrence = true;
                return $this->getTable();
            }
        };
        $table = $model->replacementTable();
        self::assertTrue($table->load($last->id));
        self::assertTrue($table->delete($last->id), (string) $table->getError());
        self::assertArrayNotHasKey('series_detached_dates', $this->rootAttributes());
        self::assertSame($all, $this->generate());
    }

    public function testDetachedFinalDateCanMoveWithoutDuplicatingTheOriginal(): void
    {
        require_once JEM_TEST_ROOT . '/site/classes/recurrencechange.class.php';
        self::assertCount(4, $this->generate());
        $original = $this->db->setQuery('SELECT * FROM #__jem_events ORDER BY dates DESC LIMIT 1')->loadAssoc();
        JemRecurrenceChange::rememberRemovedDate($this->db, $original);
        JemRecurrenceChange::rememberRemovedDate($this->db, $original);
        $this->db->setQuery("UPDATE #__jem_events SET recurrence_first_id=0, recurrence_type=0,
            dates='$this->year-04-08' WHERE id=" . (int) $original['id'])->execute();
        self::assertSame([$this->year . '-04-07'], $this->rootAttributes()['series_detached_dates']);
        self::assertSame(['03-10', '03-24', '03-31', '04-08'], $this->generate());
    }

    public function testWeeklySeriesSkipsOnlyTheClosureAndKeepsItsEnd(): void
    {
        $expected = ['03-10', '03-24', '03-31', '04-07'];
        self::assertSame($expected, $this->generate());
        self::assertSame($expected, $this->generate());
        self::assertSame(4, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_cats_event_relations')->loadResult());
        self::assertSame(3, (int) $this->db->setQuery('SELECT MAX(recurrence_counter) FROM #__jem_events')->loadResult());
    }

    public function testOrdinarySpecialDayAllowsAllDatesByDefault(): void
    {
        $this->db->setQuery("UPDATE #__jem_types SET attribs='{}'")->execute();
        self::assertSame(['03-10', '03-17', '03-24', '03-31', '04-07'], $this->generate());
    }

    public function testMultiDayOccurrenceIsSkippedEvenIfOnlyItsEndIsBlocked(): void
    {
        $this->db->setQuery("UPDATE #__jem_events SET enddates='$this->year-03-11'")->execute();
        $this->db->setQuery("UPDATE #__jem_special_days SET start_date='$this->year-03-18', end_date='$this->year-03-18'")->execute();
        self::assertSame(['03-10', '03-24', '03-31', '04-07'], $this->generate());
    }

    public function testBlockedFinalDateIsNotReplacedByALaterOccurrence(): void
    {
        $this->db->setQuery("UPDATE #__jem_special_days SET start_date='$this->year-04-07', end_date='$this->year-04-07'")->execute();
        $expected = ['03-10', '03-17', '03-24', '03-31'];
        self::assertSame($expected, $this->generate());
        self::assertSame($expected, $this->generate());
        self::assertSame($this->year . '-04-07', $this->db->setQuery('SELECT recurrence_limit_date FROM #__jem_events WHERE id=10')->loadResult());
    }

    public function testDailySeriesWithAllRemainingDatesClosedStopsAtTheLimit(): void
    {
        $this->db->setQuery("UPDATE #__jem_events SET recurrence_type=1, recurrence_limit_date='$this->year-03-12'")->execute();
        $this->db->setQuery("UPDATE #__jem_special_days SET start_date='$this->year-03-11'")->execute();
        self::assertSame(['03-10'], $this->generate());
    }

    public function testSeriesOnlyExclusionOfANonBlockingDayOrType(): void
    {
        $this->db->setQuery("UPDATE #__jem_types SET name='Festivo', attribs='{}'")->execute();
        $this->db->setQuery("UPDATE #__jem_special_days SET day_type='Festivo', access=1,
            start_date='$this->year-04-07', end_date='$this->year-04-07'")->execute();
        $this->db->setQuery("UPDATE #__jem_events SET attribs='{\"recurrence_exclusions\":[\"day:1\"]}'")->execute();
        self::assertSame(['03-10', '03-17', '03-24', '03-31'], $this->generate());
        $this->db->setQuery('DELETE FROM #__jem_cats_event_relations WHERE itemid<>10')->execute();
        $this->db->setQuery('DELETE FROM #__jem_events WHERE id<>10')->execute();
        $this->db->setQuery("UPDATE #__jem_events SET attribs='{\"recurrence_exclusions\":[\"type:101\"]}'")->execute();
        self::assertSame(['03-10', '03-17', '03-24', '03-31'], $this->generate());
        self::assertSame(['03-10', '03-17', '03-24', '03-31'], $this->generate());
        self::assertSame($this->year . '-04-07', $this->db->setQuery('SELECT recurrence_limit_date FROM #__jem_events WHERE id=10')->loadResult());
    }

    private function countSeries(int $total, bool $exclude = true): void
    {
        $this->db->setQuery("UPDATE #__jem_types SET name='Festivo', attribs='{}'")->execute();
        $this->db->setQuery("UPDATE #__jem_special_days SET day_type='Festivo', access=1,
            start_date='$this->year-04-07', end_date='$this->year-04-07'")->execute();
        $attributes = json_encode([
            'recurrence_end_mode' => 'count',
            'recurrence_exclusions' => $exclude ? ['type:101'] : [],
        ], JSON_THROW_ON_ERROR);
        $this->db->setQuery('UPDATE #__jem_events SET recurrence_limit_date=NULL, recurrence_limit=' . $total
            . ', attribs=' . $this->db->quote($attributes))->execute();
    }

    public function testCountIncludesRootButSkipsExcludedHolidayAcrossRuns(): void
    {
        $this->countSeries(5);
        $expected = ['03-10', '03-17', '03-24', '03-31', '04-14'];
        self::assertSame($expected, $this->generate());
        self::assertSame($expected, $this->generate());
        self::assertSame(4, (int) $this->db->setQuery('SELECT MAX(recurrence_counter) FROM #__jem_events')->loadResult());
        $this->db->setQuery("DELETE FROM #__jem_events WHERE dates='$this->year-04-14'")->execute();
        self::assertSame(array_slice($expected, 0, 4), $this->generate());
    }

    public function testBothEditorsCheckOccupancyBeforeSavingAndRespectRealClosures(): void
    {
        require_once JEM_TEST_ROOT . '/site/models/editevent.php';
        $settings = JemHelper::config();
        $settings->showfroregistra = 2;
        $settings->allow_event_overlap = 0;
        $this->db->setQuery('CREATE TEMPORARY TABLE #__jem_event_space_layouts (event_id INT, venue_space_id INT)')->execute();
        $this->db->setQuery("UPDATE #__jem_events SET locid=8, registra=0, reservedplaces=0, dates='$this->year-03-17',
            start_utc='$this->year-03-16 00:00:00', end_utc='$this->year-03-19 00:00:00' WHERE id=10")->execute();
        $post = Factory::getApplication()->input->post;
        $post->set('recurrence_number', 1);
        $data = ['locid' => 8, 'dates' => $this->year . '-03-10', 'recurrence_type' => 2, 'published' => 1,
            'registra' => 0, 'recurrence_end_mode' => 'count', 'recurrence_occurrences' => 3];
        foreach ([JemModelEvent::class, JemModelEditevent::class] as $class) {
            $model = new $class(['ignore_request' => true]);
            // The first conflict is on a closure. Move it to the next accepted date.
            $this->db->setQuery("UPDATE #__jem_events SET dates='$this->year-03-17', start_utc='$this->year-03-16',
                end_utc='$this->year-03-19' WHERE id=10")->execute();
            self::assertSame('free', $model->previewVenueOccupancy($data)['status']);
            $this->db->setQuery("UPDATE #__jem_events SET dates='$this->year-03-24', start_utc='$this->year-03-23',
                end_utc='$this->year-03-26' WHERE id=10")->execute();
            $blocked = $model->previewVenueOccupancy($data);
            self::assertSame('block', $blocked['status']);
            self::assertSame(['status', 'message'], array_keys($blocked));
            self::assertStringNotContainsString('Course', $blocked['message']);
            $settings->allow_event_overlap = 1;
            self::assertSame('warn', $model->previewVenueOccupancy($data)['status']);
            self::assertSame('block', $model->previewVenueOccupancy(['registra' => 2] + $data)['status']);
            $this->db->setQuery('UPDATE #__jem_events SET registra=1 WHERE id=10')->execute();
            self::assertSame('block', $model->previewVenueOccupancy($data)['status']);
            $this->db->setQuery('UPDATE #__jem_events SET registra=0 WHERE id=10')->execute();
            $settings->allow_event_overlap = 0;
        }
        self::assertSame(1, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_events')->loadResult());
    }

    public function testCountOfOneNeverCreatesAChild(): void
    {
        $this->countSeries(1);
        self::assertSame(['03-10'], $this->generate());
    }

    public function testCountWithoutExclusionUsesTheHoliday(): void
    {
        $this->countSeries(5, false);
        self::assertSame(['03-10', '03-17', '03-24', '03-31', '04-07'], $this->generate());
    }

    public function testEditorEstimatesMatchGeneratedDatesAndExtendedSeries(): void
    {
        $this->countSeries(5);
        require_once JEM_TEST_ROOT . '/site/models/editevent.php';
        $input = Factory::getApplication()->input;
        $input->post->set('recurrence_number', 1);
        $input->set('recurrence_number', 1);
        $data = ['dates' => $this->year . '-03-10', 'recurrence_type' => '2', 'published' => 1,
            'recurrence_end_mode' => 'count', 'recurrence_occurrences' => '5', 'recurrence_exclusions' => ['type:101']];
        foreach ([JemModelEvent::class, JemModelEditevent::class] as $class) {
            $model = new $class(['ignore_request' => true]);
            self::assertSame($this->year . '-04-14', $model->previewOccurrenceEnd($data)['date']);
            self::assertSame($this->year . '-04-21', $model->previewOccurrenceEnd(
                array_replace($data, ['id' => 10, 'recurrence_occurrences' => '6'])
            )['date']);
        }
        self::assertCount(5, $this->generate());
        $item = $this->db->setQuery('SELECT * FROM #__jem_events WHERE id=10')->loadObject();
        JemRecurrenceCount::bindEditor($item);
        self::assertSame('count', $item->recurrence_end_mode);
        self::assertSame(5, $item->recurrence_occurrences);
        $data['id'] = 10;
        $data['recurrence_occurrences'] = '6';
        self::assertSame(['required' => false, 'extend' => true], $model->previewRecurrenceChange($data));
        // Removing the holiday after generation must not move any existing date.
        $this->db->setQuery("UPDATE #__jem_special_days SET published=0")->execute();
        self::assertSame($this->year . '-04-21', $model->previewOccurrenceEnd($data)['date']);
        $this->db->setQuery("UPDATE #__jem_events SET title='Edited' WHERE id<>10")->execute();
        $this->db->setQuery("UPDATE #__jem_events SET recurrence_limit=6 WHERE id=10")->execute();
        self::assertSame(['03-10', '03-17', '03-24', '03-31', '04-14', '04-21'], $this->generate());
        self::assertSame(4, (int) $this->db->setQuery("SELECT COUNT(*) FROM #__jem_events WHERE title='Edited'")->loadResult());
    }

    public function testGlobalClosureAndConsecutiveExclusionsDoNotConsumeSessions(): void
    {
        $this->countSeries(5, false);
        $this->db->setQuery("UPDATE #__jem_types SET attribs='{\"block_events\":1}'")->execute();
        $this->db->setQuery("UPDATE #__jem_special_days SET access=99999, end_date='$this->year-04-14'")->execute();
        self::assertSame(['03-10', '03-17', '03-24', '03-31', '04-21'], $this->generate());
    }

    public function testMultiDayCountSkipsClosuresOnFinalDayOfOccurrence(): void
    {
        $this->countSeries(5);
        $this->db->setQuery("UPDATE #__jem_events SET enddates='$this->year-03-11'")->execute();
        $this->db->setQuery("UPDATE #__jem_special_days SET start_date='$this->year-04-08', end_date='$this->year-04-08'")->execute();
        self::assertSame(['03-10', '03-17', '03-24', '03-31', '04-14'], $this->generate());
    }

    public function testImpossibleCountIsRejectedInsteadOfGeneratingIndefinitely(): void
    {
        $this->countSeries(5);
        require_once JEM_TEST_ROOT . '/site/classes/recurrencecount.class.php';
        $event = $this->db->setQuery('SELECT * FROM #__jem_events WHERE id=10')->loadAssoc();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('COM_JEM_RECURRENCE_COUNT_UNREACHABLE');
        JemRecurrenceCount::project($event, [['weekdays' => '0,1,2,3,4,5,6']]);
    }

    public function testCountContinuesWhenSchedulingWindowMoves(): void
    {
        $this->countSeries(5);
        JemHelper::config()->recurrence_anticipation_week = 0;
        self::assertSame(['03-10'], $this->generate());
        JemHelper::config()->recurrence_anticipation_week = 24;
        self::assertSame(['03-10', '03-17', '03-24', '03-31', '04-14'], $this->generate());
    }

    /** Set up the last-day rule using the same marker as both event editors. */
    private function lastDayRule(array $changes = [], array $stored = []): array
    {
        require_once JEM_TEST_ROOT . '/site/classes/recurrencecount.class.php';
        $rule = $changes + [
            'dates' => '2027-01-01', 'recurrence_type' => 6, 'recurrence_number' => 1,
            'recurrence_bylastday' => 'L1', 'recurrence_end_mode' => 'count',
            'recurrence_occurrences' => 4, 'published' => 0,
        ];
        JemRecurrenceCount::prepare($rule, $stored);

        return $rule;
    }

    public function testLastDayStartsAfterTheFirstSessionAndPreservesSavedSchedules(): void
    {
        $new = $this->lastDayRule();
        self::assertSame('2027-03-31', JemRecurrenceCount::project($new, []));
        $edited = $this->lastDayRule(['attribs' => []], $new);
        self::assertSame('2027-03-31', JemRecurrenceCount::project($edited, []));
        $legacy = $this->lastDayRule(['attribs' => $new['attribs']], ['recurrence_type' => 6, 'attribs' => '{}']);
        self::assertSame('2027-04-30', JemRecurrenceCount::project($legacy, []));
        foreach ([
            ['2027-01-31', 'L1', 1, '2027-04-30'],
            ['2027-01-31', 'L2', 1, '2027-04-29'],
            ['2027-01-01', 'L1,L2', 1, '2027-02-27'],
            ['2027-01-01', 'L1', 2, '2027-05-31'],
            ['2028-01-01', 'L1', 1, '2028-03-31'],
        ] as [$date, $day, $interval, $expected]) {
            $rule = $this->lastDayRule(['dates' => $date, 'recurrence_bylastday' => $day, 'recurrence_number' => $interval]);
            self::assertSame($expected, JemRecurrenceCount::project($rule, []));
        }
    }

    public function testBothEditorsAndScheduledGenerationIncludeTheFirstMonthOnce(): void
    {
        $year = (int) date('Y') + 1;
        $february = date('m-d', mktime(12, 0, 0, 3, 0, $year));
        $changes = ['id' => 0, 'dates' => "$year-01-01", 'recurrence_type' => '6',
            'recurrence_occurrences' => '4', 'recurrence_exclusions' => []];
        Factory::getApplication()->input->post->set('recurrence_bylastday', 'L1');
        foreach ([JemModelEvent::class, JemModelEditevent::class] as $class) {
            self::assertSame("$year-03-31", $this->estimate($changes, $class)['date']);
        }
        JemHelper::config()->recurrence_anticipation_lastday = 30;
        $rule = $this->lastDayRule($changes);
        $attribs = $this->db->quote(json_encode($rule['attribs'], JSON_THROW_ON_ERROR));
        $this->db->setQuery("UPDATE #__jem_events SET dates='$year-01-01',recurrence_type=6,recurrence_limit=4,
            recurrence_limit_date=NULL,recurrence_bylastday='L1',attribs=$attribs WHERE id=10")->execute();
        $expected = ['01-01', '01-31', $february, '03-31'];
        self::assertSame($expected, $this->generate());
        self::assertSame($expected, $this->generate());
    }

    public function testMonthEndOnTheInclusiveDeadlineAppliesOnlyToNewSchedules(): void
    {
        $year = (int) date('Y') + 1;
        JemHelper::config()->recurrence_anticipation_lastday = 30;
        $this->db->setQuery("UPDATE #__jem_events SET dates='$year-01-01',recurrence_type=6,
            recurrence_limit_date='$year-01-31',recurrence_bylastday='L1' WHERE id=10")->execute();
        self::assertSame(['01-01'], $this->generate(), 'Existing series keeps the legacy interval.');
        $rule = $this->lastDayRule(['recurrence_end_mode' => 'date']);
        $attribs = $this->db->quote(json_encode($rule['attribs'], JSON_THROW_ON_ERROR));
        $this->db->setQuery("UPDATE #__jem_events SET attribs=$attribs WHERE id=10")->execute();
        self::assertSame(['01-01', '01-31'], $this->generate());
    }

    public function testMonthEndClosureExtendsCountButNeverAnInclusiveDeadline(): void
    {
        $year = (int) date('Y') + 1;
        $february = date('m-d', mktime(12, 0, 0, 3, 0, $year));
        JemHelper::config()->recurrence_anticipation_lastday = 30;
        $this->db->setQuery("UPDATE #__jem_special_days SET start_date='$year-01-31',end_date='$year-01-31'")->execute();
        $rule = $this->lastDayRule(['dates' => "$year-01-01", 'published' => 1]);
        self::assertSame("$year-04-30", JemRecurrenceCount::project($rule, []));
        $byDate = $this->lastDayRule(['recurrence_end_mode' => 'date']);
        $attribs = $this->db->quote(json_encode($byDate['attribs'], JSON_THROW_ON_ERROR));
        $this->db->setQuery("UPDATE #__jem_events SET dates='$year-01-01',recurrence_type=6,
            recurrence_limit_date='$year-03-31',recurrence_bylastday='L1',attribs=$attribs WHERE id=10")->execute();
        self::assertSame(['01-01', $february, '03-31'], $this->generate());
    }

    public function testIntervalsAndCountAreIndependentForEveryPeriodicRule(): void
    {
        require_once JEM_TEST_ROOT . '/site/classes/recurrencecount.class.php';
        $base = ['recurrence_limit' => 3, 'attribs' => ['recurrence_end_mode' => 'count'], 'published' => 0];
        foreach ([
            [1, 2, '2027-03-10', '', '', '2027-03-14'],
            [2, 2, '2027-03-10', '', '', '2027-04-07'],
            [2, 2, '2027-03-10', 'W:3,5', '', '2027-03-24'],
            [3, 1, '2027-01-31', '', '', '2027-05-31'],
            [4, 5, '2027-03-31', 'WE', '', '2027-09-29'],
            [5, 1, '2028-02-29', '', '', '2036-02-29'],
            [6, 1, '2027-01-31', '', 'L1', '2027-03-31'],
        ] as [$type, $interval, $start, $days, $last, $expected]) {
            $event = $base + ['recurrence_type' => $type, 'recurrence_number' => $interval, 'dates' => $start,
                'recurrence_byday' => $days, 'recurrence_bylastday' => $last];
            self::assertSame($expected, JemRecurrenceCount::project($event, []), 'Rule ' . $type);
        }
    }

    /** Run the shared estimate with the submitted values used by both event editors. */
    private function estimate(array $changes = [], string $class = JemModelEvent::class): array
    {
        require_once JEM_TEST_ROOT . '/site/models/editevent.php';
        $input = Factory::getApplication()->input;
        $input->post->set('recurrence_number', 1);
        $input->set('recurrence_number', 1);
        $model = new $class(['ignore_request' => true]);

        return $model->previewOccurrenceEnd($changes + [
            'id' => 10, 'dates' => $this->year . '-03-10', 'recurrence_type' => '2', 'published' => 1,
            'recurrence_end_mode' => 'count', 'recurrence_occurrences' => '5', 'recurrence_exclusions' => ['type:101'],
        ]);
    }

    public function testBothEditorsKeepExclusionsSeparateFromDeletedAndPendingSessions(): void
    {
        $this->countSeries(5);
        $this->db->setQuery("UPDATE #__jem_special_days SET title='Spring holiday'")->execute();
        $new = $this->estimate(['id' => 0]);
        self::assertSame([], $new['progress']);
        self::assertCount(1, $new['skipped']);
        self::assertStringContainsString('Spring holiday', $new['skipped'][0]);
        self::assertSame(4, $this->estimate()['progress']['pending']);
        self::assertCount(5, $this->generate());
        $this->db->setQuery("DELETE FROM #__jem_events WHERE dates='$this->year-04-14'")->execute();

        foreach ([JemModelEvent::class, JemModelEditevent::class] as $class) {
            $saved = $this->estimate([], $class);
            self::assertNull($saved['date']);
            self::assertSame($new['skipped'], $saved['skipped']);
            self::assertSame(['planned' => 5, 'active' => 4, 'cancelled' => 0,
                'inactive' => 0, 'removed' => 1, 'pending' => 0], $saved['progress']);
            $more = $this->estimate(['recurrence_occurrences' => '6'], $class);
            self::assertSame($this->year . '-04-21', $more['date']);
            self::assertSame(1, $more['progress']['pending']);
            self::assertSame(1, $more['progress']['removed']);
            self::assertSame([], $this->estimate(['recurrence_occurrences' => '3'], $class)['progress']);
        }
        self::assertSame(['03-10', '03-17', '03-24', '03-31'], $this->generate());
    }

    public function testProgressUsesDistinctStatesAndDoesNotReclassifyStoredDatesAsSkipped(): void
    {
        $this->countSeries(5);
        self::assertCount(5, $this->generate());
        $this->db->setQuery("UPDATE #__jem_events SET event_status='cancelled' WHERE dates='$this->year-03-17'")->execute();
        $this->db->setQuery("UPDATE #__jem_events SET published=-2 WHERE dates='$this->year-03-24'")->execute();
        $this->db->setQuery("UPDATE #__jem_events SET published=0 WHERE dates='$this->year-03-31'")->execute();
        $this->db->setQuery("UPDATE #__jem_special_days SET start_date='$this->year-03-17'")->execute();
        $result = $this->estimate();
        self::assertSame(['planned' => 5, 'active' => 2, 'cancelled' => 1,
            'inactive' => 1, 'removed' => 1, 'pending' => 0], $result['progress']);
        self::assertCount(1, $result['skipped']);
        self::assertSame($this->year . '-04-14', $result['date']);
        $this->db->setQuery("UPDATE #__jem_events SET recurrence_first_id=0 WHERE dates='$this->year-04-14'")->execute();
        self::assertSame(2, $this->estimate()['progress']['removed']);
    }

    public function testHiddenClosureShowsOnlyTheDateForBothEndModes(): void
    {
        $this->db->setQuery("UPDATE #__jem_special_days SET title='Private maintenance'")->execute();
        $input = ['id' => 0, 'recurrence_exclusions' => []];
        $end = ['recurrence_end_mode' => 'date', 'recurrence_limit_date' => $this->year . '-03-17'];
        $count = $this->estimate($input);
        $date = $this->estimate($end + $input, JemModelEditevent::class);
        self::assertCount(1, $date['skipped']);
        self::assertSame($date['skipped'], $count['skipped']);
        self::assertStringNotContainsString('Private maintenance', json_encode($date));
        self::assertStringNotContainsString(' — ', $count['skipped'][0]);
        self::assertSame([], $this->estimate(['recurrence_limit_date' => $this->year . '-03-16'] + $end + $input)['skipped']);
        $this->db->setQuery('UPDATE #__jem_special_days SET access=1')->execute();
        self::assertStringContainsString('Private maintenance', $this->estimate($input)['skipped'][0]);
        $this->db->setQuery('UPDATE #__jem_types SET access=99999')->execute();
        self::assertSame($count['skipped'], $this->estimate($input)['skipped']);
    }

    public function testSelectedDayAndMultiDayConflictRespectVisibilityAndLimitDetails(): void
    {
        $this->countSeries(5);
        $this->db->setQuery("UPDATE #__jem_special_days SET title='School holiday',
            start_date='$this->year-04-08', end_date='$this->year-04-08'")->execute();
        $input = ['enddates' => $this->year . '-03-11'];
        $visible = $this->estimate($input);
        self::assertSame($this->year . '-04-14', $visible['date']);
        self::assertStringContainsString('School holiday', $visible['skipped'][0]);
        $this->db->setQuery('UPDATE #__jem_special_days SET access=99999')->execute();
        $hidden = $this->estimate($input);
        self::assertSame($visible['date'], $hidden['date']);
        self::assertStringNotContainsString('School holiday', json_encode($hidden));
        $this->db->setQuery("UPDATE #__jem_special_days SET end_date='$this->year-06-30'")->execute();
        $daily = $this->estimate(['recurrence_type' => 1, 'dates' => $this->year . '-04-07']);
        self::assertCount(30, $daily['skipped']);
        self::assertSame($this->year . '-07-04', $daily['date']);
    }

    public function testLegacyLimitIsNotACountMode(): void
    {
        $this->db->setQuery('UPDATE #__jem_events SET recurrence_limit=1')->execute();
        self::assertSame(['03-10', '03-24', '03-31', '04-07'], $this->generate());
    }
}
