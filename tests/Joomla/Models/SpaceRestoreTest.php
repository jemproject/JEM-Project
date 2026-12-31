<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseFactory;
use Joomla\Database\DatabaseInterface;
use Joomla\DI\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Exercise the actual state writers using only connection-local InnoDB tables. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SpaceRestoreTest extends TestCase
{
    private DatabaseInterface $db;
    private object $writer;

    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (getenv('JEM_TEST_TEMP_TABLES') !== '1' || !is_file($root . '/configuration.php')) {
            self::markTestSkipped('Requires a local Joomla test site and temporary tables.');
        }
        $loader = require $root . '/libraries/vendor/autoload.php';
        $loader->addPsr4('Joomla\\CMS\\', $root . '/libraries/src');
        require_once $root . '/configuration.php';
        $config = new JConfig();
        self::assertContains($config->host, ['localhost', '127.0.0.1']);
        $this->db = (new DatabaseFactory())->getDriver('mysqli', [
            'host' => $config->host, 'user' => $config->user, 'password' => $config->password,
            'database' => $config->db, 'prefix' => 'rooms_' . bin2hex(random_bytes(5)) . '_',
        ]);
        $container = new Container();
        $container->share('DatabaseDriver', $this->db);
        $container->alias(DatabaseInterface::class, 'DatabaseDriver');
        (new ReflectionProperty(Factory::class, 'container'))->setValue(null, $container);
        require_once JEM_TEST_ROOT . '/tests/Support/recurrence_source_stream.php';
        stream_wrapper_register('jemrecurrence', RecurrenceSourceStream::class);
        define('JPATH_SITE', 'jemrecurrence://site');
        define('JPATH_ADMINISTRATOR', JPATH_SITE . '/administrator');
        define('JPATH_ROOT', $root);
        class_alias(SpaceRestoreIdentity::class, 'JemFactory');
        class_alias(SpaceRestoreIdentity::class, 'JemHelper');
        Factory::$application = new class {
            public function getDispatcher(): Joomla\Event\Dispatcher
            {
                return new Joomla\Event\Dispatcher();
            }
        };
        Factory::$language = new class {
            public function _($key, ...$args): string
            {
                return $key;
            }
        };
        require_once JEM_TEST_ROOT . '/site/classes/eventschedule.class.php';
        require_once JEM_TEST_ROOT . '/admin/tables/event.php';
        require_once JEM_TEST_ROOT . '/site/models/myevents.php';
        $this->sql("CREATE TEMPORARY TABLE #__jem_events (
            id INT PRIMARY KEY, title VARCHAR(40), published INT, created_by INT DEFAULT 7,
            checked_out INT DEFAULT 0, checked_out_time DATETIME, event_status VARCHAR(25),
            start_utc DATETIME, end_utc DATETIME, parent_event_id INT DEFAULT 0,
            locid INT DEFAULT 1, dates DATE DEFAULT '2027-01-27', times TIME, enddates DATE, endtimes TIME,
            timezone_mode VARCHAR(20), timezone VARCHAR(60), attribs TEXT, venue_snapshot TEXT,
            registra INT DEFAULT 0, reservedplaces INT DEFAULT 0,
            datimage VARCHAR(30), fullimage VARCHAR(30), image_path VARCHAR(30)
        ) ENGINE=InnoDB");
        $this->sql('CREATE TEMPORARY TABLE #__jem_event_space_layouts (
            event_id INT, venue_space_id INT, PRIMARY KEY(event_id,venue_space_id)
        ) ENGINE=InnoDB');
        $this->sql('CREATE TEMPORARY TABLE #__jem_venue_spaces (id INT PRIMARY KEY, venue_id INT, name VARCHAR(30)) ENGINE=InnoDB');
        $this->sql('CREATE TEMPORARY TABLE #__jem_venues (id INT PRIMARY KEY, venue VARCHAR(30)) ENGINE=InnoDB');
        $this->sql("INSERT INTO #__jem_venues VALUES (1,'Cinema')");
        $this->sql("INSERT INTO #__jem_venue_spaces VALUES (1,1,'Auditorium'),(2,1,'Studio')");
        $this->sql("INSERT INTO #__jem_events (id,title,published,start_utc,end_utc) VALUES
            (1,'Original',-2,'2027-01-27 18:00','2027-01-27 20:00'),
            (2,'Replacement',1,'2027-01-27 19:00','2027-01-27 21:00'),
            (3,'Other',-2,'2027-01-27 18:00','2027-01-27 20:00')");
        $this->sql('UPDATE #__jem_events SET times=TIME(start_utc), endtimes=TIME(end_utc)');
        $this->sql('CREATE TEMPORARY TABLE #__jem_register (event INT, status INT, waiting INT, reserved_assigned INT)');
        $this->sql('INSERT INTO #__jem_event_space_layouts VALUES (1,1),(2,1),(3,2)');
    }

    private function sql(string $sql): void
    {
        $this->db->setQuery($sql)->execute();
    }

    private function change(bool $frontend, array $ids, int $state): bool
    {
        if (!$frontend) {
            $this->writer = new JemTableEvent($this->db);

            try {
                return $this->writer->publish($ids, $state, 7);
            } catch (DomainException $error) {
                $this->writer->setError($error->getMessage());

                return false;
            }
        }

        $this->writer = (new ReflectionClass(JemModelMyevents::class))->newInstanceWithoutConstructor();
        $this->writer->setDatabase($this->db);

        return $this->writer->publish($ids, $state);
    }

    private function states(): array
    {
        return array_map('intval', $this->db->setQuery('SELECT published FROM #__jem_events ORDER BY id')->loadColumn());
    }

    public static function writers(): iterable
    {
        yield 'Events' => [false];
        yield 'My Events' => [true];
    }

    #[DataProvider('writers')]
    public function testConflictRejectsWholeSelection(bool $frontend): void
    {
        foreach ([1, 0, 2] as $state) {
            self::assertFalse($this->change($frontend, [3, 1], $state));
            self::assertSame([-2, 1, -2], $this->states());
            self::assertSame('COM_JEM_EVENT_SPACE_RESTORE_CONFLICT', $this->writer->getError());
            if ($frontend) {
                self::assertSame(0, $this->writer->getState('publish.updated'));
            }
        }
    }

    #[DataProvider('writers')]
    public function testTwoRestoredEventsCannotClaimTheSameRoom(bool $frontend): void
    {
        self::assertTrue($this->change($frontend, [2], -2));
        self::assertFalse($this->change($frontend, [1, 2], 1));
        self::assertSame([-2, -2, -2], $this->states());
        self::assertTrue($this->change($frontend, [1, 3], 1));
        self::assertSame([1, -2, 1], $this->states());
    }

    #[DataProvider('writers')]
    public function testMissingRoomUsesTheVenueOnRestore(bool $frontend): void
    {
        $this->sql('DELETE FROM #__jem_event_space_layouts WHERE event_id=3');
        self::assertFalse($this->change($frontend, [3], 1));
        self::assertSame([-2, 1, -2], $this->states());
    }

    #[DataProvider('writers')]
    public function testTouchingIntervalsAndNoVenueAreAllowed(bool $frontend): void
    {
        $this->sql("UPDATE #__jem_events SET start_utc='2027-01-27 20:00', times='20:00' WHERE id=2");
        $this->sql('DELETE FROM #__jem_event_space_layouts WHERE event_id=3');
        $this->sql('UPDATE #__jem_events SET locid=0 WHERE id=3');
        self::assertTrue($this->change($frontend, [1, 3], 1));
        self::assertSame([1, 1, 1], $this->states());
    }

    #[DataProvider('writers')]
    public function testAnyAssignedRoomAndNestedRollback(bool $frontend): void
    {
        $this->db->transactionStart();
        $this->sql('INSERT INTO #__jem_event_space_layouts VALUES (3,1)');
        self::assertFalse($this->change($frontend, [3], 1));
        self::assertSame([-2, 1, -2], $this->states());
        self::assertSame(4, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_event_space_layouts')->loadResult());
        $this->db->transactionRollback();
        self::assertTrue($this->change($frontend, [3], 1));
    }

    public function testEditorCanStillAuditAnAuthorisedOverrideButRestoringCannot(): void
    {
        require_once JEM_TEST_ROOT . '/admin/classes/spaceavailability.class.php';
        $event = ['locid' => 1, 'dates' => '2027-01-27', 'times' => '18:00', 'endtimes' => '20:00'];
        $context = ['physical_active' => true, 'assignments' => [['venue_space_id' => 1]]];
        $this->db->transactionStart();
        try {
            SpaceRestoreIdentity::$allowOverlap = true;
            $audit = JemSpaceAvailabilityService::assertAvailable($event, $context, 1, true, 'Shared session', true);
            self::assertCount(1, $audit);
            self::assertSame(2, $audit[0]['conflicting_event_id']);
            self::assertSame('Shared session', $audit[0]['reason']);
            SpaceRestoreIdentity::$allowOverlap = false;
            self::assertFalse($this->change(false, [1], 1));
            self::assertSame([-2, 1, -2], $this->states());
        } finally {
            $this->db->transactionRollback();
        }
    }

    public function testBackendControllerReportsConflictInsteadOfSuccess(): void
    {
        require_once JEM_TEST_ROOT . '/admin/controllers/events.php';
        foreach (['publish', 'unpublish', 'archive'] as $task) {
            // The authorised table is the boundary after Joomla's model filters the selection.
            $controller = new class ($task, new JemTableEvent($this->db)) extends JemControllerEvents {
                public function __construct(string $task, private JemTableEvent $table)
                {
                    $this->input = new Joomla\Input\Input(['cid' => [1]]);
                    $this->task = $task;
                }

                public function checkToken($method = 'post', $redirect = true)
                {
                    return true;
                }

                public function getModel($name = 'Event', $prefix = 'JemModel', $config = [])
                {
                    return $this->table;
                }

                protected function getRedirectUrlToList(): string
                {
                    return 'index.php?option=com_jem&view=events';
                }

                public function result(): array
                {
                    return [$this->messageType, $this->message];
                }
            };
            $controller->publish();
            self::assertSame(['error', 'COM_JEM_EVENT_SPACE_RESTORE_CONFLICT'], $controller->result());
            self::assertSame([-2, 1, -2], $this->states());
        }
    }

    #[DataProvider('writers')]
    public function testCheckedOutConflictDoesNotBlockAnotherRoom(bool $frontend): void
    {
        $this->sql('UPDATE #__jem_events SET checked_out=99 WHERE id=1');
        self::assertTrue($this->change($frontend, [1, 3], 0));
        self::assertSame([-2, 1, 0], $this->states());
        if ($frontend) {
            self::assertSame(1, $this->writer->getState('publish.updated'));
            self::assertSame(1, $this->writer->getState('publish.skipped'));
        }
    }

    #[DataProvider('writers')]
    public function testInvalidIntervalBlocksRestorationAndLeavesOtherRowsUnchanged(bool $frontend): void
    {
        $this->sql('UPDATE #__jem_events SET end_utc=NULL WHERE id=3');
        self::assertFalse($this->change($frontend, [2, 3], 0));
        self::assertSame([-2, 1, -2], $this->states());
    }

    #[DataProvider('writers')]
    public function testSiblingsStillConflictButCancelledRestoresDoNotOccupyRooms(bool $frontend): void
    {
        $this->sql('UPDATE #__jem_events SET parent_event_id=9');
        self::assertFalse($this->change($frontend, [1], 1));
        $this->sql("UPDATE #__jem_events SET event_status='cancelled' WHERE id=1");
        self::assertTrue($this->change($frontend, [1], 1));
        self::assertSame([1, 1, -2], $this->states());
    }

    #[DataProvider('writers')]
    public function testCancelledEventsAndDirectProgrammeRelationships(bool $frontend): void
    {
        $this->sql("UPDATE #__jem_events SET event_status='cancelled' WHERE id=2");
        self::assertTrue($this->change($frontend, [1], 1));
        self::assertTrue($this->change($frontend, [1], -2));
        $this->sql("UPDATE #__jem_events SET event_status='scheduled', parent_event_id=1 WHERE id=2");
        self::assertTrue($this->change($frontend, [1], 1));
    }
}

final class SpaceRestoreIdentity
{
    public static function globalattribs(): \Joomla\Registry\Registry
    {
        return new \Joomla\Registry\Registry();
    }

    public static bool $allowOverlap = false;

    public static function getEventTimeZoneName(object $event): string
    {
        return 'UTC';
    }

    public static function config(): object
    {
        return (object) ['allow_event_overlap' => self::$allowOverlap];
    }

    public static function getUser(): self
    {
        return new self();
    }

    public function get($key): int
    {
        return 7;
    }

    public function can($action, $entity, $id, $owner): bool
    {
        return $owner === 7;
    }
}
