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
}
