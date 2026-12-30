<?php
declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Language;
use Joomla\CMS\Table\Table;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once dirname(__DIR__) . '/JoomlaTestCase.php';

/** Exercise the actual JEM table, model and housekeeping policy on connection-local tables. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EventHousekeepingTest extends JoomlaTestCase
{
    private object $db;
    private object $operator;

    protected function setUp(): void
    {
        if (defined('JPATH_SITE') && !defined('JPATH_ADMINISTRATOR')) {
            define('JPATH_ADMINISTRATOR', JPATH_SITE . '/administrator');
        }
        self::bootJoomlaSite();
        $app = Factory::getApplication();
        $app->setSession(Factory::getContainer()->get('session.cli'));
        $app->loadLanguage(new Language('en-GB'));
        Factory::$language = $app->getLanguage();
        $app->input->set('option', 'com_jem');
        defined('JPATH_COMPONENT_ADMINISTRATOR') || define('JPATH_COMPONENT_ADMINISTRATOR', JEM_TEST_ROOT . '/admin');
        require_once JEM_TEST_ROOT . '/site/helpers/helper.php';
        require_once JEM_TEST_ROOT . '/admin/models/event.php';
        require_once JEM_TEST_ROOT . '/admin/classes/housekeepingevents.class.php';
        Table::addIncludePath(JEM_TEST_ROOT . '/admin/tables');
        $this->operator = new class extends JemUser {
            public bool $allow = true;

            public function authorise($action, $assetname = null)
            {
                return $this->allow || $action === 'jem.tools.manage';
            }
        };
        $this->operator->id = 97;
        $app->loadIdentity($this->operator);
        $app->getSession()->set('user', $this->operator);
        (new ReflectionProperty(JemUser::class, 'instances_jemuser'))->setValue(null, [97 => $this->operator]);
        $this->db = Factory::getContainer()->get('DatabaseDriver');
        $this->db->transactionStart();
        foreach (['events', 'cats_event_relations', 'links', 'register', 'config', 'register_history', 'ticket_operations',
            'event_series', 'event_prices', 'capacity_pools', 'event_space_layouts', 'event_routes', 'notifications', 'reminders'] as $name) {
            $definition = $this->db->setQuery("SHOW CREATE TABLE #__jem_$name")->loadRow()[1];
            $this->sql(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $definition));
        }
        $this->sql("INSERT INTO #__jem_config(keyname,value) VALUES ('oldevent','1'),('minus','9'),('globalattribs','{}')");
        $this->add(10, '2000-01-01');
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->transactionRollback();
        }
    }

    private function sql(string $sql): void
    {
        $this->db->setQuery($sql)->execute();
    }

    private function add(int $id, string $date): void
    {
        $this->sql("INSERT INTO #__jem_events(id, title, alias, dates, published, introtext, `fulltext`, created_by_alias, metadata, attribs)
            VALUES ($id, 'Event $id', 'event-$id', '$date', 1, '', '', '', '{}', '{}')");
        $this->sql("INSERT INTO #__jem_cats_event_relations(itemid,catid) VALUES ($id, 1)");
    }

    private function review(): array
    {
        return JemHousekeepingEvents::preview($this->db, '2000-01-01', '2000-01-31')['items'];
    }

    private function row(int $id): array
    {
        return $this->db->setQuery('SELECT * FROM #__jem_events WHERE id = ' . $id)->loadAssoc() ?: [];
    }

    public function testUpgradeIsIdempotentAndPreservesDelayAndOtherChoices(): void
    {
        require_once JEM_TEST_ROOT . '/script.php';
        $script = new com_jemInstallerScript();
        $method = new ReflectionMethod($script, 'migrateAutomaticDeletion');
        foreach ([1 => 2, 0 => 0, 2 => 2, 3 => 3] as $before => $after) {
            $this->sql("UPDATE #__jem_config SET value='$before' WHERE keyname='oldevent'");
            self::assertSame($before === 1, $method->invoke($script));
            self::assertFalse($method->invoke($script));
            self::assertSame($after, (int) $this->db->setQuery("SELECT value FROM #__jem_config WHERE keyname='oldevent'")->loadResult());
            self::assertSame(9, (int) $this->db->setQuery("SELECT value FROM #__jem_config WHERE keyname='minus'")->loadResult());
        }
    }

    public function testRangeUsesInclusiveEndDatesAndRejectsFutureOpenOrInvertedDates(): void
    {
        $this->add(11, '1999-12-30');
        $this->add(12, '2000-01-11');
        $this->add(13, '2000-01-18');
        $this->sql("UPDATE #__jem_events SET enddates='2000-01-31' WHERE id=11");
        $this->sql("UPDATE #__jem_events SET enddates='2000-02-01' WHERE id=12");
        $this->sql('UPDATE #__jem_events SET dates=NULL WHERE id=13');
        self::assertSame([10, 11], array_keys($this->review()));
        foreach (['', '1999-12-31', '2000-02-30', JemHelper::getJoomlaDate(), '2099-12-31'] as $end) {
            try {
                JemHousekeepingEvents::validateRange('2000-01-01', $end);
                self::fail($end);
            } catch (InvalidArgumentException $e) {
                self::assertSame('COM_JEM_PAST_EVENTS_RANGE_ERROR', $e->getMessage());
            }
        }
        $this->operator->allow = false;
        self::assertSame([], $this->review());
    }

    public function testReviewCannotDeleteAnUnselectedOrChangedEvent(): void
    {
        $this->add(11, '2000-01-02');
        $preview = $this->review();
        $model = new JemModelEvent(['ignore_request' => true]);
        $this->sql("UPDATE #__jem_events SET dates='2099-03-01' WHERE id=11");
        self::assertFalse($model->deleteReviewedEvent(11, $preview[11]['snapshot']));
        self::assertNotEmpty($this->row(11));
        self::assertNotEmpty($this->row(10));
        $this->expectException(InvalidArgumentException::class);
        JemHousekeepingEvents::selection($preview, [10, 12]);
    }

    public function testManualDeletionUsesJemModelAndLeavesOtherEventsIntact(): void
    {
        $this->add(11, '2000-01-02');
        $model = new JemModelEvent(['ignore_request' => true]);
        $selected = JemHousekeepingEvents::selection($this->review(), [10]);
        self::assertTrue($model->deleteReviewedEvent(10, $selected[10]), (string) $model->getError());
        self::assertSame([], $this->row(10));
        self::assertNotEmpty($this->row(11));
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_cats_event_relations WHERE itemid=10')->loadResult());
    }

    public function testBookingAddedAfterPreviewPreventsDeletion(): void
    {
        $items = $this->review();
        $this->sql("INSERT INTO #__jem_register (event,uid,status,comment,reference) VALUES (10,97,1,'','TEST10')");
        self::assertSame('COM_JEM_PAST_EVENTS_HISTORY', $this->review()[10]['reason']);
        $model = new JemModelEvent(['ignore_request' => true]);
        self::assertFalse($model->deleteReviewedEvent(10, $items[10]['snapshot']));
        self::assertNotEmpty($this->row(10));
    }

    public function testReviewBlocksCheckedOutEventsAndTicketHistoryWithoutLiveAttendees(): void
    {
        $this->add(11, '2000-01-02');
        $this->sql('UPDATE #__jem_events SET checked_out=15 WHERE id=10');
        $this->sql("INSERT INTO #__jem_ticket_operations
            (operation_reference,fingerprint,registration_id,registration_reference,registration_revision,
            event_id,action,allocations,actor_user_id,occurred)
            VALUES ('OP11','test',100,'T11',1,11,'payment','[]',97,'2000-01-02 12:00:00')");
        $review = $this->review();
        self::assertSame('COM_JEM_PAST_EVENTS_CHECKED_OUT', $review[10]['reason']);
        self::assertSame('COM_JEM_PAST_EVENTS_HISTORY', $review[11]['reason']);
        self::assertSame('', $review[11]['snapshot']);
    }

    public function testCustomDatesProtectTheRootAndCheckPermissionAgainAtDeletion(): void
    {
        $this->add(11, '2099-01-01');
        $this->sql('INSERT INTO #__jem_event_series (id,root_event_id) VALUES (9,10)');
        $this->sql('UPDATE #__jem_events SET series_id=9');
        self::assertSame('COM_JEM_EVENT_ACTIVE_SERIES', $this->review()[10]['reason']);
        $this->sql('UPDATE #__jem_events SET published=0 WHERE id=11');
        $snapshot = $this->review()[10]['snapshot'];
        self::assertNotEmpty($snapshot);
        $this->operator->allow = false;
        $model = new JemModelEvent(['ignore_request' => true]);
        self::assertFalse($model->deleteReviewedEvent(10, $snapshot));
        self::assertNotEmpty($this->row(10));
    }

    public function testCompletedRootUnlocksOnlyAfterAllDatesHavePassed(): void
    {
        $this->add(11, '2000-01-08');
        $this->sql("UPDATE #__jem_events SET recurrence_number=1,recurrence_type=2,recurrence_limit_date='2000-01-08'");
        $this->sql('UPDATE #__jem_events SET recurrence_first_id=10 WHERE id=11');
        $this->sql('UPDATE #__jem_events SET published=-2 WHERE id=10');
        $table = Table::getInstance('Event', 'JemTable');
        self::assertTrue($table->load(10));
        $this->sql("UPDATE #__jem_events SET recurrence_limit_date='2099-12-01' WHERE id=10");
        self::assertFalse($table->delete(10));
        self::assertNotEmpty($this->row(10));
        $this->sql("UPDATE #__jem_events SET recurrence_limit_date='2000-01-08' WHERE id=10");
        self::assertSame('', $this->review()[10]['reason']);
        self::assertNotEmpty($this->row(10));
        $model = new JemModelEvent(['ignore_request' => true]);
        $ids = [10];
        self::assertTrue($model->delete($ids), (string) $model->getError());
        self::assertSame([], $this->row(10));
        self::assertNotEmpty($this->row(11));
    }

    public function testPendingCountSurvivesGapsAndOldEventModes(): void
    {
        $this->sql("UPDATE #__jem_events SET recurrence_number=1,recurrence_type=5,recurrence_limit=2,"
            . "attribs='{\"recurrence_end_mode\":\"count\"}'");
        self::assertSame('COM_JEM_EVENT_ACTIVE_SERIES', $this->review()[10]['reason']);
        $this->db->transactionCommit();
        foreach ([1, 2, 3] as $mode) {
            $this->sql('UPDATE #__jem_events SET published=1 WHERE id=10');
            self::assertTrue(JemAutomaticCleanup::run($this->db, $mode, '2000-01-02'));
            self::assertSame(2, (int) $this->row(10)['published']);
        }
        $this->db->transactionStart();
    }

    public function testActiveRootProtectedThenManuallyDeletableWithoutCascading(): void
    {
        $this->add(11, '2099-01-01');
        $this->sql("UPDATE #__jem_events SET recurrence_number=1,recurrence_type=2,recurrence_limit_date='2099-01-01'");
        $this->sql('UPDATE #__jem_events SET recurrence_first_id=10 WHERE id=11');
        $this->sql('UPDATE #__jem_events SET published=-2 WHERE id=10');
        $model = new JemModelEvent(['ignore_request' => true]);
        $ids = [10];
        self::assertFalse($model->delete($ids));
        self::assertSame('COM_JEM_EVENT_ACTIVE_SERIES', $this->review()[10]['reason']);
        $this->sql("INSERT INTO #__jem_register (event,uid,status,comment,reference) VALUES (11,97,1,'','TEST11')");
        try {
            JemSpaceAvailabilityService::updatePublication($this->db, [11], 0, null);
            self::fail('A future booked session cannot be deactivated.');
        } catch (DomainException $error) {
            self::assertSame(1, (int) $this->row(11)['published']);
        }
        $this->sql('UPDATE #__jem_register SET status=-1 WHERE event=11');
        self::assertSame(1, JemSpaceAvailabilityService::updatePublication($this->db, [11], 0, null));
        self::assertNotEmpty($this->row(10));
        $ids = [10];
        self::assertTrue($model->delete($ids), (string) $model->getError());
        self::assertSame([], $this->row(10));
        self::assertSame(0, (int) $this->row(11)['recurrence_first_id']);
    }
}
